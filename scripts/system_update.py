#!/usr/bin/env python3
"""Prepare one source update in an expendable, clean CI checkout.

Only the checkout selects repositories, baseline revisions and release channels.
Do not run this in a live farm. The resulting commit is tested on a different VM.
"""
import base64
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[1]
MW = ROOT / 'mediawiki'
TARGETS = ROOT / 'docs/upgrade-targets.json'
SHA = re.compile('[0-9a-f]{40}')
OPERATION = re.compile('[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}')
NAME = re.compile('[a-zA-Z0-9][a-zA-Z0-9_-]{0,99}')
# Primary fingerprint published at https://www.mediawiki.org/keys/keys.html
RELEASE_SIGNER = '1D98867E82982C8FE0ABC25F9B69B3109D3BB7B0'
CORE_EXCLUDES = {'extensions', 'skins', 'vendor', 'images', 'cache', 'cw_cache', 'docker'}
PROTECTED = {'PrivateSettings.php', 'LocalSettings.php', 'ConfigSettings.php', 'GlobalSettings.php',
             'S3Settings.php', 'ManageWikiExtensions.php', 'composer.local.json', 'composer.lock'}
EXT_EXCLUDES = {'node_modules', 'vendor', 'composer.lock', 'gitinfo.json', 'version'}


def require(condition, explanation):
    if not condition:
        raise ValueError(explanation)


def git(*args, cwd=None, data=None):
    return subprocess.check_output(
        ['git', '-c', 'core.hooksPath=/dev/null', '-c', 'credential.helper=', '-c',
         'protocol.file.allow=never', *args], input=data, cwd=cwd or ROOT,
        env={**os.environ, 'GIT_TERMINAL_PROMPT': '0', 'GIT_CONFIG_GLOBAL': '/dev/null'}, timeout=300)


def download(url, dest, limit):
    subprocess.run(['curl', '--disable', '--fail', '--silent', '--show-error', '--proto', '=https',
                    '--retry', '3', '--max-time', '180', '--max-filesize', str(limit),
                    '--output', dest, url], check=True)
    require(0 < dest.stat().st_size <= limit, 'Unexpected release download size')


def keyring(directory):
    keys = directory / 'keys.txt'
    download('https://www.mediawiki.org/keys/keys.txt', keys, 512 * 1024)
    block = keys.read_text().split(RELEASE_SIGNER + '\n', 1)[-1]
    require(block.startswith('-----BEGIN PGP PUBLIC KEY BLOCK-----'), 'Release key missing')
    lines = block.split('-----END PGP PUBLIC KEY BLOCK-----', 1)[0].splitlines()[1:]
    path = directory / 'release.gpg'
    path.write_bytes(base64.b64decode(''.join(x for x in lines if x and not x.startswith('=') and ':' not in x), validate=True))
    return path


def verify_archive(path, keys):
    status = subprocess.check_output(['gpgv', '--status-fd=1', '--keyring', keys,
                                      str(path) + '.sig', path], text=True)
    signatures = [line.split() for line in status.splitlines() if line.startswith('[GNUPG:] VALIDSIG ')]
    require(len(signatures) == 1 and signatures[0][-1] == RELEASE_SIGNER, 'Untrusted release signature')
    return hashlib.sha256(path.read_bytes()).hexdigest()


def release_number(value):
    require(isinstance(value, str) and re.fullmatch(r'1\.\d{2}\.(?:0|[1-9]\d{0,4})', value), 'Invalid stable version')
    return tuple(map(int, value.split('.')))


def check_version(before, after):
    old, new = release_number(before), release_number(after)
    require(old[:2] == new[:2] and old < new, 'Only a newer patch on the installed release line is allowed')


def safe_name(name):
    parts = name.split('/')
    require(name and all(part not in ('', '.', '..') and not part.lower().startswith(('.git/', '.env'))
                         and part.lower() not in ('.git', '.gitmodules', '.gitattributes', '.lfsconfig', '.user.ini')
                         for part in parts) and '\\' not in name and not re.search(r'[\x00-\x1f\x7f]', name),
            'Unsafe source path ' + repr(name))
    return parts


def extract_core(path, version, dest):
    # Do not use extractall, follow symlinks or trust tar ownership and modes.
    files = {}
    limit = 1024 ** 3
    with tarfile.open(path, 'r:gz') as archive:
        for item in archive:
            prefix, _, name = item.name.partition('/')
            require(prefix == 'mediawiki-' + version, 'Unexpected release root')
            if item.isdir() or name.split('/')[0] in CORE_EXCLUDES:
                continue
            safe_name(name)
            require(item.isfile() and name not in files and name not in PROTECTED,
                    'Unexpected core release entry ' + name)
            limit -= item.size
            require(limit >= 0 and item.size < 64 * 1024 * 1024, 'Oversize release')
            output = dest / name
            output.parent.mkdir(exist_ok=True, parents=True)
            with archive.extractfile(item) as source, output.open('xb') as target:
                shutil.copyfileobj(source, target)
            files[name] = output
    require('includes/Defines.php' in files and 'composer.json' in files, 'Incomplete release')
    return files


def merge_manifest(old, local, new, path=()):
    if local == old or local == new:
        return new
    if old == new:
        return local
    if all(isinstance(value, dict) for value in (old, local, new)):
        missing = object()
        merged = {}
        for key in dict.fromkeys([*new, *local, *old]):
            result = merge_manifest(old.get(key, missing), local.get(key, missing),
                                    new.get(key, missing), (*path, key))
            if result is not missing:
                merged[key] = result
        return merged
    # An exact same-major upstream pin may supersede an intermediate farm
    # security bump. Never lower a local pin or replace a custom constraint.
    if len(path) == 2 and path[0] == 'require':
        versions = [tag_number(x) for x in (old, local, new)]
        if all(versions) and versions[0] < versions[1] < versions[2] and versions[0][0] == versions[2][0]:
            return new
    raise ValueError('Conflicting Composer edit at ' + '/'.join(path))


def merge_bytes(name, old, local, new):
    if local == new or old == new:
        return local
    if local == old:
        return new
    require(None not in (old, local, new), 'Local addition or deletion conflicts with upstream at ' + name)
    if name.endswith('/composer.json'):
        merged = merge_manifest(*map(json.loads, (old, local, new)))
        return (json.dumps(merged, ensure_ascii=False, indent='\t') + '\n').encode()
    require(all(b'\0' not in value for value in [old, local, new]), 'Conflicting binary edits at ' + name)
    with tempfile.TemporaryDirectory() as tmp:
        paths = [Path(tmp) / filename for filename in ('local', 'baseline', 'upstream')]
        for path, data in zip(paths, (local, old, new)):
            path.write_bytes(data)
        result = subprocess.run(['git', 'merge-file', '-p', *paths], stdout=subprocess.PIPE)
        require(result.returncode == 0, 'Local patch conflicts with upstream at ' + name)
        return result.stdout


def edit(root, name, old, new, executable=False):
    safe_name(name)
    dest = root / name
    require(dest.resolve() == dest and dest.is_relative_to(root) and root.resolve() == root,
            'Refusing symlink or path escape at ' + str(dest))
    local = dest.read_bytes() if dest.exists() else None
    value = merge_bytes(str(dest.relative_to(ROOT)), old, local, new)
    if local == value:
        return
    if value is None:
        dest.unlink()
    else:
        dest.parent.mkdir(exist_ok=True, parents=True)
        dest.write_bytes(value)
        if local is None and executable:
            dest.chmod(0o755)


def port_core(pin, version, directory):
    check_version(pin['version'], version)
    keys = keyring(directory)
    copies = []
    for number in [pin['version'], version]:
        path = directory / ('mediawiki-' + number + '.tar.gz')
        url = 'https://releases.wikimedia.org/mediawiki/' + number.rsplit('.', 1)[0] + '/' + path.name
        download(url, path, 200 * 1024 * 1024)
        download(url + '.sig', Path(str(path) + '.sig'), 65536)
        digest = verify_archive(path, keys)
        if number == pin['version']:
            require(pin['sha256'] == digest and pin['archive_url'] == url, 'Baseline does not match the farm pin')
        copies.append(extract_core(path, number, directory / number))
    before, after = copies
    for name in sorted(before.keys() | after.keys()):
        old = before[name].read_bytes() if name in before else None
        new = after[name].read_bytes() if name in after else None
        if old != new:
            edit(MW, name, old, new)
    pin.update(version=version, archive_url=url, sha256=digest)
    print('Verified both signed archives and ported core to ' + version, flush=True)


def tag_number(value):
    if not isinstance(value, str) or not re.fullmatch(r'v?\d+(?:\.\d+){1,3}', value):
        return None
    return tuple(int(x) for x in value.lstrip('v').split('.'))


def extension_ref(pin, ref, release):
    if pin.get('branch') == ref and ref in {release, 'master', 'main'}:
        return 'refs/heads/' + ref
    previous, candidate = tag_number(pin.get('tag')), tag_number(ref)
    require(previous and candidate and previous[0] == candidate[0] and previous < candidate,
            'Unpinned branch change, major upgrade or version downgrade')
    return 'refs/tags/' + ref


def port_extension(name, pin, change, release, directory):
    require(NAME.fullmatch(name) and set(change) == {'name', 'ref', 'commit'}, 'Invalid extension selection')
    folder = MW / 'extensions' / name
    require(folder.is_dir() and folder.resolve() == folder, 'Missing top-level component ' + name)
    base, target, ref = pin['commit'], change['commit'], change['ref']
    require(SHA.fullmatch(base) and SHA.fullmatch(target) and base != target, 'Invalid revision for ' + name)
    full_ref = extension_ref(pin, ref, release)
    url = pin['repository']
    require(re.fullmatch(r'https://(?:github\.com|gitlab\.com|git\.average\.name)/[\w.-]+(?:/[\w.-]+)+', url)
            and '..' not in url, 'Untrusted repository for ' + name)
    print('Checking ' + name + ' on ' + ref + ' at ' + target, flush=True)
    repo = directory / name
    git('init', '--bare', '--quiet', str(repo))
    git('fetch', '--quiet', '--no-tags', '--depth=256', url, full_ref, cwd=repo)
    # Keep the audited SHA throughout subdivision. A branch may advance but
    # the chosen revision must still belong to it. Never accept a moved tag.
    head = git('rev-parse', 'FETCH_HEAD^{commit}', cwd=repo).decode().strip()
    if head != target:
        if not full_ref.startswith('refs/heads/'):
            raise RuntimeError('Upstream tag moved since the audit for ' + name)
        git('merge-base', '--is-ancestor', target, head, cwd=repo)
    try:
        git('merge-base', '--is-ancestor', base, target, cwd=repo)
    except subprocess.CalledProcessError as error:
        raise ValueError('Review missing or divergent baseline for ' + name) from error
    entries = git('diff-tree', '-r', '-z', '--no-commit-id', '--no-renames', '--raw', '--no-abbrev',
                  base, target, cwd=repo).decode().rstrip('\0').split('\0')
    require(len(entries) % 2 == 0, 'No source delta for ' + name)
    for record, path in zip(entries[::2], entries[1::2]):
        old_mode, mode, old_id, new_id, status = record[1:].split()
        parts = safe_name(path)
        require(old_mode in ('000000', '100644', '100755') and mode in ('000000', '100644', '100755'),
                'Symlink or submodule change in ' + name + '/' + path)
        require(parts[0] not in EXT_EXCLUDES, 'Dependency or generated file needs review in ' + name + '/' + path)
        old = None if status == 'A' else git('cat-file', 'blob', old_id, cwd=repo)
        new = None if status == 'D' else git('cat-file', 'blob', new_id, cwd=repo)
        edit(folder, path, old, new, mode == '100755')
    pin['commit'] = target
    if 'tag' in pin:
        pin['tag'] = ref


def update_dependencies(targets, names, directory):
    """Only the pinned Composer, in a sandbox with no App token or checkout access."""
    tool = targets['composer']
    ready = False
    review = False
    for name in names:
        project = MW / 'extensions' / name if name else MW
        manifest = project / 'composer.json'
        relative = str(manifest.relative_to(ROOT))
        if not git('diff', '--name-only', 'HEAD', '--', relative):
            continue
        require(manifest.is_file(), 'Composer manifest removal requires review')
        before = json.loads(git('show', 'HEAD:' + relative))
        after = json.loads(manifest.read_text())
        require(all(before.get(key) == after.get(key) for key in
                    ('repositories', 'config', 'type', 'extra', 'scripts', 'autoload', 'replace', 'provide')),
                'Composer installation settings need review in ' + relative)
        changes = set()
        for key in ['require', 'require-dev', 'conflict']:
            old, new = before.get(key, {}), after.get(key, {})
            for package in old.keys() | new.keys():
                if old.get(package) == new.get(package):
                    continue
                require(re.fullmatch(r'[a-z0-9._-]+/[a-z0-9._-]+', package),
                        'Platform requirement changed in ' + relative)
                if key != 'require-dev' and package not in old.keys() & new.keys():
                    review = True
                changes.add(package)
        if not changes:
            continue
        lock = project / 'composer.lock'
        vendor = project / 'vendor'
        if name and not lock.exists():
            require(before.get('require') == after.get('require') and before.get('conflict') == after.get('conflict'),
                    'Review shared dependencies for ' + name)
            continue
        if name and ('extensions/' + name + '/composer.json') in (MW / 'composer.local.json').read_text():
            require(before.get('require') == after.get('require'), 'Update the merged farm requirements manually for ' + name)
        if not ready:
            require(re.fullmatch(r'2\.\d+\.\d+', tool['version']), 'Invalid Composer tool version')
            phar = directory / 'composer.phar'
            download('https://getcomposer.org/download/' + tool['version'] + '/composer.phar', phar, 8 * 1024 * 1024)
            require(hashlib.sha256(phar.read_bytes()).hexdigest() == tool['sha256'], 'Composer tool hash mismatch')
            subprocess.run(['docker', 'build', '--target', 'php', '-f', 'docker/mediawiki/Dockerfile',
                            '-t', 'cloudwiki-update-php:local', '.'], cwd=ROOT, check=True)
            ready = True
        work = directory / ('composer-' + (name or 'core'))
        work.mkdir()
        shutil.copy2(manifest, work)
        shutil.copy2(lock, work)
        if vendor.is_dir():
            shutil.copytree(vendor, work / 'vendor')
        if not name:
            shutil.copytree(MW / 'includes/Composer', work / 'includes/Composer')
            local = MW / 'composer.local.json'
            shutil.copy2(local, work)
            for member in json.loads(local.read_text())['extra']['merge-plugin']['include']:
                safe_name(member)
                (work / member).parent.mkdir(parents=True)
                shutil.copy2(MW / member, work / member)
        else:
            # Optimized autoload maps also need the project's own source code.
            shutil.copytree(project, work, dirs_exist_ok=True, symlinks=True,
                            ignore=shutil.ignore_patterns('.git', 'vendor', 'node_modules'))
        def composer(*args):
            subprocess.run(['docker', 'run', '--rm', '--cap-drop=ALL', '--security-opt=no-new-privileges',
                            '--user', f'{os.getuid()}:{os.getgid()}', '-e', 'COMPOSER_HOME=/tmp/composer',
                            '--entrypoint', 'php', '-v', f'{work}:/work', '-w', '/work',
                            '-v', f'{phar}:/composer.phar:ro', 'cloudwiki-update-php:local',
                            '/composer.phar', '--no-interaction', '--no-scripts',
                            *(['--no-plugins'] if name else []), *args], timeout=540, check=True)
        composer('update', '--no-install', '--with-dependencies', '--minimal-changes', '--no-progress', *sorted(changes))
        updated = work / 'composer.lock'
        metadata = vendor / 'composer/installed.json'
        with_dev = metadata.exists() and json.loads(metadata.read_text()).get('dev') is True
        def installed_packages(path):
            definition = json.loads(path.read_text())
            packages = definition['packages'] + (definition.get('packages-dev', []) if with_dev else [])
            return {package['name']: package for package in packages}
        previous = installed_packages(lock)
        current = installed_packages(updated)
        if previous != current:
            require(vendor.is_dir(), 'Runtime dependencies changed without a tracked vendor tree')
            for key in previous.keys() | current.keys():
                if key not in previous or key not in current:
                    review = True
                elif previous[key] != current[key]:
                    old, new = tag_number(previous[key]['version']), tag_number(current[key]['version'])
                    if not old or not new or old[0] != new[0] or new < old:
                        review = True
            install_mode = [] if with_dev else ['--no-dev']
            composer('install', *install_mode, '--prefer-dist', '--no-progress')
            composer('check-platform-reqs', *install_mode)
            composer('audit', '--locked', '--no-dev')
            require(not any(p.is_symlink() for p in (work / 'vendor').rglob('*')), 'Review vendor symlinks')
            shutil.rmtree(vendor)
            shutil.copytree(work / 'vendor', vendor)
        shutil.copy2(updated, lock)
    return review


def migration_path(path):
    # The extension identifier is not a migration indicator (ParserMigration).
    path = re.sub(r'^mediawiki/extensions/[^/]+/', 'mediawiki/extensions/', path)
    return bool(re.search(r'(?i)(\.sql(?:\.gz)?$|/(?:sql|schemas?|db_patches|maintenance/archives)/|'
                          r'(?:schema(?:update|change)|databaseupdater|updater\.php$|migration))', path))


def screen_changes(files, roots):
    review = False
    for path in files:
        if path in ('docs/upgrade-targets.json', 'docs/dependency-inventory.json'):
            continue
        require(any(path.startswith(root + '/') for root in roots), 'Unexpected change outside selection ' + path)
        parts = PurePosixPath(path).parts
        require(parts[0] == 'mediawiki' and len(parts) > 1 and parts[1] not in PROTECTED - {'composer.lock'}
                and parts[1] not in CORE_EXCLUDES - {'vendor', 'extensions'}
                and (parts[1] != 'extensions' or 'mediawiki' not in roots), 'Protected path ' + path)
        require(not (ROOT / path).is_symlink(), 'Refusing new symlink ' + path)
        if migration_path(path) or path.endswith('/.htaccess'):
            print('Hold for maintenance review: ' + path)
            review = True
    changes = git('diff', '--cached', '--no-ext-diff', '--unified=0', '--', '*.php', '*/extension*.json')
    if re.search(rb'(?im)^[+-].*(?:LoadExtensionSchemaUpdates|addExtension(?:Table|Field|Index|Update)|'
                 rb'addPostDatabaseUpdateMaintenance|(?:ALTER|CREATE|DROP)\s+TABLE\b|DatabaseUpdater\b)', changes):
        print('Hold for review of schema hooks or database changes')
        review = True
    return review


def prepare(raw, operation, directory):
    require(OPERATION.fullmatch(operation) and len(raw.encode()) <= 60000, 'Invalid update request')
    plan = json.loads(raw)
    base = plan['base']
    require(SHA.fullmatch(base) and git('rev-parse', 'HEAD').decode().strip() == base, 'Source revision changed')
    require(not git('status', '--porcelain'), 'The update workspace must be clean')
    targets = json.loads(TARGETS.read_text())
    kind = plan['kind']
    if kind == 'verify':
        # Exercise bundle transport and the disposable test farm with the
        # current tree. The workflow never publishes this empty commit.
        require(set(plan) == {'kind', 'base'}, 'Unexpected rehearsal input')
        git('-c', 'user.name=CloudWiki updates', '-c', 'user.email=41898282+github-actions[bot]@users.noreply.github.com',
            'commit', '--allow-empty', '--quiet', '-m', 'CloudWiki update rehearsal')
        return git('rev-parse', 'HEAD').decode().strip(), 'verify'
    review = False
    if kind == 'revert':
        require(set(plan) == {'base', 'kind', 'previous'} and SHA.fullmatch(plan['previous']), 'Invalid rollback request')
        require(git('show', '-s', '--format=%P', 'HEAD').decode().strip() == plan['previous'] and
                re.search(rb'^CloudWiki (?:core|extensions) update\n', git('show', '-s', '--format=%B', 'HEAD')),
                'Only the immediately preceding updater change can be reversed')
        git('revert', '--no-commit', 'HEAD')
        roots = ['mediawiki/extensions'] if git('diff', '--cached', '--name-only', '--', 'mediawiki/extensions') else ['mediawiki']
    else:
        if kind == 'core':
            require(set(plan) == {'kind', 'base', 'version'}, 'Invalid core plan')
            port_core(targets['core'], plan['version'], directory)
            names = ['']
            roots = ['mediawiki']
        else:
            require(kind == 'extensions' and set(plan) == {'kind', 'base', 'extensions'}
                    and 1 <= len(plan['extensions']) <= 350, 'Invalid extension plan')
            release = 'REL' + targets['core']['version'].rsplit('.', 1)[0].replace('.', '_')
            names = [change['name'] for change in plan['extensions']]
            require(len(set(names)) == len(names), 'Repeated component')
            for change in plan['extensions']:
                name = change['name']
                port_extension(name, targets['extensions'][name], change, release, directory)
            roots = ['mediawiki/extensions/' + name for name in names]
        review = update_dependencies(targets, names, directory)
        TARGETS.write_text(json.dumps(targets, indent=2, ensure_ascii=False) + '\n')
        subprocess.run([sys.executable, 'scripts/inventory.py'], cwd=ROOT, check=True)
        # The Actions workspace is pristine. Include supplied runtime files even if upstream ignores them.
        git('add', '-f', '--', *roots, 'docs/upgrade-targets.json', 'docs/dependency-inventory.json')
    files = git('diff', '--cached', '--name-only', '--no-renames', '-z').decode().rstrip('\0').split('\0')
    require(any(path.startswith('mediawiki/') for path in files), 'No source changes to test')
    require(not git('ls-files', '-u'), 'Unresolved changes')
    review = screen_changes(files, roots) or review
    subprocess.run([sys.executable, 'scripts/verify-checkout.py'], cwd=ROOT, check=True)
    message = f'CloudWiki {kind} update\n\nOperation: {operation}\nPlan: {hashlib.sha256(raw.encode()).hexdigest()}'
    git('-c', 'user.name=CloudWiki updates', '-c', 'user.email=41898282+github-actions[bot]@users.noreply.github.com',
        'commit', '--quiet', '-m', message)
    sha = git('rev-parse', 'HEAD').decode().strip()
    require(git('show', '-s', '--format=%P', 'HEAD').decode().strip() == base, 'Invalid candidate parent')
    print(f'Prepared {sha} with {len(files)} changed files.')
    return sha, 'review' if review else 'online'


def main():
    require(os.environ.get('GITHUB_ACTIONS') == 'true' and os.environ.get('GITHUB_REF') == 'refs/heads/main',
            'Run through the trusted workflow on main')
    try:
        with tempfile.TemporaryDirectory() as directory:
            commit, gate = prepare(os.environ['UPDATE_PLAN'], os.environ['UPDATE_OPERATION'], Path(directory))
    except (ValueError, subprocess.CalledProcessError) as error:
        # Network, runner and transport errors must stop the cycle. Only
        # deterministic selection errors and a failed locked audit can split it.
        if isinstance(error, ValueError) or (
                error.returncode in (1, 2, 3) and error.cmd[-3:] == ['audit', '--locked', '--no-dev']):
            with open(os.environ['GITHUB_OUTPUT'], 'a') as output:
                print('revision_failure=true', file=output)
        raise
    git('bundle', 'create', str(Path(os.environ['RUNNER_TEMP']) / 'candidate.bundle'), 'HEAD', '^HEAD^')
    with open(os.environ['GITHUB_OUTPUT'], 'a') as output:
        print('commit=' + commit, 'gate=' + gate, sep='\n', file=output)


if __name__ == '__main__':
    main()
