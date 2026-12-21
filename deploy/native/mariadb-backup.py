#!/usr/bin/python3
"""Cold-restore-ready physical MariaDB streams for both native farms."""
import fcntl
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time

STATE = Path('/var/lib/cloudwiki-db-backup')
PASSWORD = Path('/etc/cloudwiki-backup/password')
REPO = 's3:s3.us-east-2.amazonaws.com/cloudwiki01/backups/native-mariadb'
HOST = 'cloudwiki-native'
FARMS = {'beta': 'wiki-beta', 'production': 'cloudwiki'}
RESERVE = 1024 ** 3


def restic(*args, cwd=None):
    secrets = json.loads(Path('/etc/cloudwiki/secrets/farm.json').read_text())
    env = dict(os.environ, RESTIC_REPOSITORY=REPO, RESTIC_PASSWORD_FILE=str(PASSWORD),
               AWS_DEFAULT_REGION='us-east-2', GOMAXPROCS='2')
    for name in ('aws_access_key_id', 'aws_secret_access_key', 'aws_session_token'):
        if secrets.get(name):
            env[name.upper()] = secrets[name]
    return subprocess.check_output(['restic', '--no-cache', *args], cwd=cwd, env=env)


def digest(path):
    h = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b''):
            h.update(block)
    return h.hexdigest()


def capture(farm, dest):
    sock = f'/run/{FARMS[farm]}-db/mysql.sock'
    version, datadir = subprocess.check_output([
        'mariadb', '--no-defaults', '--socket=' + sock, '-NBe', 'SELECT VERSION(), @@datadir'
    ], text=True).strip().split('\t')
    if not version.startswith('12.3.'):
        raise RuntimeError('Unexpected MariaDB version')
    size = int(subprocess.check_output(['du', '-sb', datadir]).split()[0])
    archive = dest / (farm + '.xb.zst')
    with tempfile.TemporaryDirectory(dir=STATE) as tmp:
        subprocess.run(['bash', '-eo', 'pipefail', '-c',
                        'mariadb-backup --no-defaults --backup --user=root --socket="$1" '
                        '--stream=xbstream --target-dir="$2" 2> "$2/log" | zstd -q -1 -T1 > "$3" '
                        '&& grep -q "completed OK!" "$2/log"', 'backup', sock, tmp, archive], check=True)
    subprocess.run(['zstd', '-qt', archive], check=True)
    return dict(version=version, size=size, sha256=digest(archive))


def prepare(archive, dest):
    subprocess.run(['bash', '-eo', 'pipefail', '-c',
                    'zstd -dc "$1" | mbstream -x', 'extract', archive], cwd=dest, check=True)
    with (dest / 'prepare.log').open('wb') as log:
        subprocess.run(['mariadb-backup', '--no-defaults', '--prepare', '--target-dir=' + str(dest)],
                       stdout=log, stderr=subprocess.STDOUT, check=True)
    if (dest / 'innodb_corrupted_pages').exists() or not (dest / 'mysql').is_dir():
        raise RuntimeError('Invalid prepared database')


def verify(snapshot, manifest):
    with tempfile.TemporaryDirectory(dir=STATE) as tmp:
        restored = Path(tmp)
        restic('restore', snapshot, '--target', tmp, '--verify')
        if json.loads((restored / 'manifest.json').read_text()) != manifest:
            raise RuntimeError('Restored manifest mismatch')
        for farm in FARMS:
            archive = restored / (farm + '.xb.zst')
            meta = manifest[farm]
            if digest(archive) != meta['sha256']:
                raise RuntimeError('Restored checksum mismatch: ' + farm)
            if shutil.disk_usage(tmp).free < meta['size'] + RESERVE:
                raise RuntimeError('Insufficient space for restore check: ' + farm)
            with tempfile.TemporaryDirectory(dir=STATE) as db:
                prepare(archive, Path(db))
            print(f'{farm} remote restore, SHA-256 and prepare passed', flush=True)


def backup():
    with tempfile.TemporaryDirectory(dir=STATE) as tmp:
        dest = Path(tmp)
        manifest = {}
        for farm in FARMS:
            print('Capturing ' + farm, flush=True)
            manifest[farm] = capture(farm, dest)
        (dest / 'manifest.json').write_text(json.dumps(manifest) + '\n')
        output = restic('backup', '--json', '--host', HOST, '--tag', 'pending', '.', cwd=tmp)
        snapshot = json.loads(output.splitlines()[-1])['snapshot_id']
    verify(snapshot, manifest)
    restic('tag', '--set', 'verified', snapshot)
    (STATE / 'last-success.tmp').write_text(json.dumps(dict(created=int(time.time()), farms=manifest)) + '\n')
    (STATE / 'last-success.tmp').replace(STATE / 'last-success.json')
    print('Verified both farms off-host', flush=True)
    restic('forget', '--host', HOST, '--group-by', 'host', '--tag', 'verified',
           '--keep-last', '7', '--keep-daily', '14', '--keep-weekly', '4', '--keep-monthly', '3',
           '--prune')


def main():
    os.umask(0o077)
    if sys.argv[1:] == ['--init']:
        restic('init')
        return
    if sys.argv[1:] == ['--snapshots']:
        print(restic('snapshots', '--host', HOST).decode())
        return
    if sys.argv[1:]:
        raise SystemExit('Expected --init, --snapshots or no arguments')
    with Path('/var/lib/cloudwiki/deploy.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        backup()


if __name__ == '__main__':
    main()
