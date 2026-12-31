import importlib.util
import io
import json
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
import time
import unittest
from unittest.mock import patch
import uuid

ROOT = Path(__file__).resolve().parents[2]


def module(name, path):
    spec = importlib.util.spec_from_file_location(name, ROOT / path)
    value = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(value)
    return value


up = module('system_update', 'scripts/system_update.py')
native = module('native_updates', 'deploy/native/control.py')


class WorkflowFailures(unittest.TestCase):
    def test_only_revision_rejections_enable_subdivision(self):
        for error, marker in [
                (ValueError('conflicting edit'), True),
                (subprocess.CalledProcessError(1, ['composer', 'audit', '--locked', '--no-dev']), True),
                (subprocess.CalledProcessError(100, ['composer', 'audit', '--locked', '--no-dev']), False),
                (subprocess.CalledProcessError(128, ['git', 'fetch']), False),
                (RuntimeError('moved tag'), False)]:
            with self.subTest(error=error), tempfile.TemporaryDirectory() as folder:
                output = Path(folder) / 'result'
                with patch.dict(up.os.environ, GITHUB_ACTIONS='true', GITHUB_REF='refs/heads/main',
                                UPDATE_PLAN='{}', UPDATE_OPERATION='id', GITHUB_OUTPUT=str(output)), \
                        patch.object(up, 'prepare', side_effect=error), self.assertRaises(type(error)):
                    up.main()
                self.assertEqual(output.exists() and 'revision_failure=true' in output.read_text(), marker)


class PortTests(unittest.TestCase):
    def test_only_stable_patches(self):
        up.check_version('1.47.9', '1.47.10')
        for bad in ['1.48.0', '1.47.9', '1.47.8', '1.47.11-rc', '1.47.010', '../1.47.10']:
            with self.assertRaises(ValueError):
                up.check_version('1.47.9', bad)

    def test_extension_channel_requires_pinned_branch_or_same_major_tag(self):
        self.assertEqual(up.extension_ref({'branch': 'main'}, 'main', 'REL1_47'), 'refs/heads/main')
        self.assertEqual(up.extension_ref({'tag': 'v2.9.0'}, 'v2.10.0', 'REL1_47'), 'refs/tags/v2.10.0')
        for ref in ['main', 'master', 'REL1_46', 'REL1_48', '3.0.0', 'v2.4.2', 'refs/tags/v2.9.1']:
            with self.assertRaises(ValueError):
                up.extension_ref({'branch': 'REL1_47', 'tag': 'v2.6.0'}, ref, 'REL1_47')

    def test_preserves_clean_changes_and_rejects_overlaps_and_binary_edits(self):
        base = b'hello\nworld\n1\n2\n3\n4\nend\n'
        local = base.replace(b'hello', b'custom')
        new = base.replace(b'end', b'upstream')
        self.assertEqual(up.merge_bytes('x', base, local, new), new.replace(b'hello', b'custom'))
        self.assertEqual(up.merge_bytes('x', base, base, None), None)
        self.assertEqual(up.merge_bytes('x', None, None, new), new)
        for conflict in [(base, local, None), (None, local, new), (base, local, base.replace(b'hello', b'another')),
                         (b'\0', b'\0binary', b'\0asset')]:
            with self.assertRaises(ValueError):
                up.merge_bytes('x', *conflict)

    def test_composer_preserves_overrides_and_only_supersedes_intermediate_security_bumps(self):
        base = {'require': {'a/b': '2.3.0'}, 'require-dev': {'c/d': '1'}}
        local = {'require': {'a/b': '2.3.1'}, 'require-dev': {'c/d': '1', 'farm/tool': '2'}}
        new = {'require': {'a/b': '2.3.2'}, 'require-dev': {}}
        self.assertEqual(up.merge_manifest(base, local, new), {'require': {'a/b': '2.3.2'}, 'require-dev': {'farm/tool': '2'}})
        for value in ['2.2.8', '3.0.0', '^2.3', None]:
            with self.assertRaises(ValueError):
                up.merge_manifest(base, local, {'require': {'a/b': value}})

    def test_protects_paths_and_farm_configuration(self):
        for bad in ['.git/hooks/pre-commit', 'foo/.Git/config', '../secret', '/root', 'folder//a', 'etc\\b', '.env.prod', 'a\nb']:
            with self.assertRaises(ValueError):
                up.safe_name(bad)
        for bad in ['.github/workflows/deploy.yml', 'mediawiki/LocalSettings.php', 'mediawiki/skins/Test/foo',
                    'mediawiki/extensions/Example/extension.json', 'mediawiki/images/temp']:
            with self.assertRaises(ValueError):
                up.screen_changes([bad], ['mediawiki'])
        with patch.object(up, 'git', return_value=b'+ public function onLoadExtensionSchemaUpdates()'):
            self.assertTrue(up.screen_changes(['mediawiki/extensions/Example/Hooks.php'], ['mediawiki/extensions/Example']))
        for path in ['Table.sql', 'includes/installer/MysqlUpdater.php', 'x/schema/a.json', 'x/maintenance/archives/patch']:
            self.assertTrue(up.migration_path(path))

    def test_extension_name_is_not_a_migration(self):
        root = 'mediawiki/extensions/ParserMigration/'
        for path in ('i18n/vi.json', 'package-lock.json'):
            self.assertFalse(up.migration_path(root + path))
        for path in ('sql/table.sql', 'maintenance/MigrateMigration.php', 'migrations/foo.json', 'schema/a.json'):
            self.assertTrue(up.migration_path(root + path))

    def test_archive_rejects_links_traversal_protected_names_and_invalid_root(self):
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory)
            for path, link in [('mediawiki-1.47.2/LocalSettings.php', False), ('mediawiki-1.47.2/../escape', False),
                               ('mediawiki-1.47.2/includes/file', True), ('other/source.php', False)]:
                with tarfile.open(work / 'bad.tar.gz', 'w:gz') as tar:
                    item = tarfile.TarInfo(path)
                    if link:
                        item.type, item.linkname = tarfile.SYMTYPE, '/etc'
                    tar.addfile(item, io.BytesIO())
                with self.assertRaises(ValueError):
                    up.extract_core(work / 'bad.tar.gz', '1.47.2', work / 'result')
                self.assertFalse((work / 'escape').exists())

    def test_archive_does_not_replace_vendored_trees(self):
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory)
            with tarfile.open(work / 'release.tar.gz', 'w:gz') as tar:
                for path in ['includes/Defines.php', 'composer.json', 'extensions/Score/file', 'skins/A/file', 'vendor/x']:
                    tar.addfile(tarfile.TarInfo('mediawiki-1.47.2/' + path), io.BytesIO())
            self.assertEqual(set(up.extract_core(work / 'release.tar.gz', '1.47.2', work / 'files')),
                             {'includes/Defines.php', 'composer.json'})

    def test_only_the_pinned_signer_can_authorize_an_archive(self):
        with patch.object(subprocess, 'check_output', return_value='[GNUPG:] VALIDSIG forged\n'):
            with self.assertRaises(ValueError):
                up.verify_archive(Path('missing'), 'test.gpg')


class RehearsalTest(unittest.TestCase):
    def test_real_git_bundle_includes_only_candidate_and_can_be_verified_on_another_checkout(self):
        with tempfile.TemporaryDirectory() as folder:
            base = Path(folder)
            root = base / 'origin'
            root.mkdir()
            def git(*args, cwd=root):
                return subprocess.check_output(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid',
                    '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', *args], cwd=cwd).decode().strip()
            git('init', '-q')
            targets = root / 'targets.json'
            targets.write_text('{}')
            git('add', 'targets.json')
            git('commit', '--quiet', '-m', 'baseline')
            revision = git('rev-parse', 'HEAD')
            clone = base / 'clone'
            git('clone', '--quiet', '--depth=1', root.as_uri(), str(clone))
            with patch.object(up, 'ROOT', root), patch.object(up, 'TARGETS', targets):
                plan = json.dumps({'base': revision, 'kind': 'verify'})
                with self.assertRaises(ValueError):
                    up.prepare(plan, '../untrusted', base)
                commit, gate = up.prepare(plan, str(uuid.uuid4()), base)
                self.assertEqual(gate, 'verify')
                git('bundle', 'create', str(base / 'candidate.bundle'), 'HEAD', '^HEAD^')
            git('-c', 'fetch.fsckObjects=true', 'fetch', '-q', '--no-tags', str(base / 'candidate.bundle'), 'HEAD', cwd=clone)
            self.assertEqual(git('rev-parse', 'FETCH_HEAD', cwd=clone), commit)
            self.assertEqual(git('show', '-s', '--format=%P', 'FETCH_HEAD', cwd=clone), revision)


class NativePhpTest(unittest.TestCase):
    def test_preflight_uses_web_service_identity_without_worker_secrets(self):
        with patch.object(native, 'active', return_value=Path('/var/www')), \
             patch.dict(native.os.environ, {'CLOUDWIKI_GITHUB_TOKEN': 'private-test-value'}), \
             patch.object(native, 'run') as runner:
            native.php_manage('preflight')
            with self.assertRaises(ValueError):
                native.php_manage('other')
        runner.assert_called_once()
        args, options = runner.call_args
        command = args[0]
        self.assertEqual(command[0], '/usr/bin/systemd-run')
        self.assertEqual(command[-4:], ['--', '/usr/bin/php8.5', '/var/www/docker/mediawiki/manage.php', 'preflight'])
        for required in ['User=www-data', 'Group=www-data', 'NoNewPrivileges=yes',
                         'ProtectSystem=strict', 'WorkingDirectory=/var/www/mediawiki',
                         'EnvironmentFile=/etc/cloudwiki/production.env', 'RuntimeMaxSec=3600',
                         'ReadWritePaths=/var/lib/cloudwiki-native /run/cloudwiki-native',
                         '--wait', '--collect', '--pipe']:
            self.assertIn(required, command)
        self.assertNotIn('private-test-value', str(runner.call_args))
        self.assertEqual(options['env'], {'PATH': '/usr/bin:/bin'})
        self.assertEqual(options['data'], b'')
        self.assertFalse(options['capture'])

    def test_service_and_wiki_probes_use_same_web_identity(self):
        with patch.object(native, 'active', return_value=Path('/var/www')), \
             patch.object(native, 'environment', return_value={'MW_DOMAIN': 'example.test'}), \
             patch.object(native, 'run'), patch.object(native, 'web_php') as php:
            native.probe()
            self.assertEqual([item.args for item in php.call_args_list], [
                ('/var/www/docker/mediawiki/health.php',),
                ('/var/www/docker/mediawiki/dispatch-health.php', 'jobs'),
                ('/var/www/docker/mediawiki/dispatch-health.php', 'provision'),
            ])
            php.reset_mock()
            php.return_value = b'firstwiki\nsecondwiki\n'
            native.probe_update()
            self.assertEqual([item.args for item in php.call_args_list], [
                ('/var/www/docker/mediawiki/manage.php', 'list'),
                ('maintenance/run.php', 'showSiteStats', '--wiki=firstwiki'),
                ('maintenance/run.php', 'showSiteStats', '--wiki=secondwiki'),
            ])
            php.assert_called_with('maintenance/run.php', 'showSiteStats', '--wiki=secondwiki', timeout=60)
            php.return_value = b'firstwiki\n--invalid argument\n'
            with self.assertRaises(RuntimeError):
                native.probe_update()
            php.side_effect = RuntimeError('PHP failed')
            with self.assertRaisesRegex(RuntimeError, 'PHP failed'):
                native.probe()


class NativeCheckoutTest(unittest.TestCase):
    def test_drift_is_reported_without_blocking_online_updates(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(native, 'STATE', Path(folder)), \
             patch.object(native, 'git', return_value=b''), patch.object(native, 'capture_config', return_value={
                 'modified': 'new', 'added': 'new'}):
            baseline = native.STATE / native.CONFIG_BASELINE
            original = json.dumps({'files': {'modified': 'old', 'removed': 'old'}})
            baseline.write_text(original)
            info = native.overview()
            self.assertTrue(info['updateConfigReady'])
            self.assertEqual(info['configuration']['status'], 'changed')
            self.assertEqual(len(info['configuration']['files']), 3)
            with self.assertRaisesRegex(RuntimeError, 'Native configuration differs'):
                native.assert_clean()
            self.assertEqual(baseline.read_text(), original)
            baseline.unlink()
            self.assertTrue(native.overview()['updateConfigReady'])

    def test_dirty_checkout_fast_forward_and_recovery(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(native, 'ROOT', Path(folder)), \
             patch.object(native, 'STATE', Path(folder) / '.git/state'), patch.object(native, 'capacity'), \
             patch.object(native, 'active', return_value=Path(folder)):
            root = Path(folder)
            git = native.git
            git('init', '-q', '--initial-branch=main')
            def commit():
                git('add', '-A')
                git('-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-qm', 'test')
                return git('rev-parse', 'HEAD').decode().strip()
            (root / '.gitignore').write_text('ignored\n')
            for name in ['local', 'target', 'deleted']:
                (root / name).write_text('base')
            base = commit()
            git('switch', '-qc', 'candidate')
            (root / 'target').write_text('update')
            (root / 'ignored').write_text('update')
            git('add', '-f', 'ignored')
            new = commit()
            git('switch', '-q', 'main')
            (root / 'local').write_text('staged')
            git('add', 'local')
            (root / 'local').write_text('unstaged')
            (root / 'deleted').unlink()
            (root / 'new file').write_text('untracked')
            paths = ['target', 'ignored']
            for name in paths:
                (root / name).write_text('collision')
                with self.assertRaisesRegex(RuntimeError, 'overlap'):
                    native.check_update_paths(base, new, paths)
                if name == 'ignored':
                    (root / name).unlink()
                else:
                    git('restore', 'target')
            edits = native.check_update_paths(base, new, paths)
            state = native.edit_state(edits, base)
            native.backup_edits(edits, base)
            with tarfile.open(next(native.STATE.glob('update-edits/*/files.tar'))) as archive:
                self.assertEqual(set(archive.getnames()), {'local', 'new file'})
            git('merge', '--ff-only', '--no-overwrite-ignore', new)
            self.assertEqual(native.edit_state(native.local_edits(), new), state)
            git('read-tree', '-m', '-u', new, base)
            git('update-ref', 'refs/heads/main', base, new)
            self.assertEqual(native.local_edits(), edits)
            self.assertEqual(native.edit_state(edits, base), state)
            self.assertEqual((root / 'target').read_text(), 'base')


    def test_update_and_recovery_keep_the_checkout_readable_and_state_private(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(native, 'ROOT', Path(folder)):
            root = Path(folder)
            target = root / 'docs/upgrade-targets.json'
            ref = root / '.git/refs/heads/main'
            target.parent.mkdir()
            native.git('init', '-q', '--initial-branch=main')
            def commit(message):
                native.git('add', '--', 'docs/upgrade-targets.json')
                native.git('-c', 'user.name=Test', '-c', 'user.email=test@example.invalid',
                           'commit', '-qm', message)
                return native.git('rev-parse', 'HEAD').decode().strip()
            target.write_text('old')
            before = commit('Base')
            native.git('switch', '-qc', 'update')
            target.write_text('new')
            after = commit('Candidate')
            native.git('switch', '-q', 'main')
            original = native.os.umask(0o077)
            try:
                for action, flag, commit_id, content in [('merge', '--ff-only', after, 'new'),
                                                         ('reset', '--keep', before, 'old')]:
                    native.git(action, flag, commit_id)
                    self.assertEqual(target.read_text(), content)
                    for path in [target, ref]:
                        self.assertEqual(path.stat().st_mode & 0o777, 0o644)
                    marker = root / ('private-' + action)
                    marker.touch()
                    self.assertEqual(marker.stat().st_mode & 0o777, 0o600)
            finally:
                native.os.umask(original)

    def test_authenticated_git_operations_keep_the_private_mask(self):
        with patch.object(native, 'run') as runner:
            for cmd in ['fetch', 'push']:
                native.git(cmd, '--no-tags', token='test-only')
                self.assertEqual(runner.call_args.kwargs['umask'], -1)


class NativeGateTest(unittest.TestCase):
    def setUp(self):
        self.commit, self.base = '1' * 40, '2' * 40
        self.operation = str(uuid.uuid4())
        self.approval = dict(kind='extensions', operation=self.operation, base=self.base, backup=int(time.time()), planHash='3' * 64)
        self.paths = ['mediawiki/extensions/Test/Hook.php']
        self.pushed = []
        self.parent = self.base

    def git(self, *args, **kwargs):
        if args[0] == 'branch':
            return b'main\n'
        if args[:2] == ('rev-parse', 'HEAD'):
            return self.base.encode()
        if args[:2] == ('rev-parse', 'FETCH_HEAD'):
            return getattr(self, 'fetched', self.commit).encode()
        if args[0] == 'show':
            if args[2] == '--format=%P':
                return self.parent.encode()
            return f"CloudWiki extensions update\n\nOperation: {self.operation}\nPlan: {'3' * 64}\n".encode()
        if args[0] == 'diff':
            return '\0'.join(self.paths).encode()
        if args[0] == 'fetch' and args[-1] == 'refs/heads/main':
            self.fetched = getattr(self, 'remote', self.commit)
        if args[0] == 'push':
            self.pushed.append(args)
        return b''

    def promote(self, **overrides):
        with patch.object(native, 'active', return_value=native.ROOT), patch.object(native, 'git', self.git), \
             patch.object(native, 'check_update_backup'), patch.object(native, 'capacity'), \
             patch.object(native, 'php_manage'):
            native.promote_update(self.commit, {**self.approval, **overrides}, 'fixture')

    def test_activation_retry_requires_exact_published_candidate_without_another_push(self):
        self.promote(resumePublished=True)
        self.remote = self.base
        with self.assertRaisesRegex(RuntimeError, 'changed before activation'):
            self.promote(resumePublished=True)
        self.assertFalse(self.pushed)

    def test_exact_one_parent_lease(self):
        self.promote()
        self.assertEqual(len(self.pushed), 1)
        self.assertIn('--force-with-lease=refs/heads/main:' + self.base, self.pushed[0])
        self.assertIn(self.commit + ':refs/heads/main', self.pushed[0])

    def test_native_gate_ignores_component_name_only(self):
        self.paths = ['mediawiki/extensions/ParserMigration/i18n/vi.json']
        self.promote()
        self.assertEqual(len(self.pushed), 1)

    def test_mismatch_or_migration_never_advances_main(self):
        for overrides in [{'operation': 'oops'}, {'planHash': '4' * 64}, {'base': self.commit}, {'kind': 'core'}]:
            with self.assertRaises((RuntimeError, ValueError)):
                self.promote(**overrides)
        for path in ['.github/workflows/untrusted.yml', 'mediawiki/LocalSettings.php',
                     'mediawiki/extensions/ParserMigration/includes/Migration.php', 'mediawiki/extensions/Example/install.sql', 'mediawiki/extensions/Test/schema/patch.json']:
            self.paths = [path]
            with self.assertRaises(RuntimeError):
                self.promote()
        self.parent = self.base + ' ' + self.commit
        with self.assertRaises(RuntimeError):
            self.promote()
        self.assertFalse(self.pushed)

    def test_missing_backup_stops_promotion(self):
        with patch.object(native, 'git', self.git), \
             patch.object(native, 'check_update_backup', side_effect=RuntimeError('denied')):
            with self.assertRaisesRegex(RuntimeError, 'denied'):
                native.promote_update(self.commit, self.approval, 'fixture')
        self.assertFalse(self.pushed)


if __name__ == '__main__':
    unittest.main()
