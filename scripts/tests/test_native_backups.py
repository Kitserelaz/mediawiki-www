"""Guard the retention decisions and remote backup acceptance criteria."""
import importlib.util
import json
import os
from pathlib import Path
from types import SimpleNamespace
import tempfile
import unittest
from unittest.mock import patch


def load(name):
    path = Path(__file__).resolve().parents[2] / 'deploy/native' / (name + '.py')
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


retention = load('retention')
backup = load('mariadb-backup')


class RecoveryTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.c = SimpleNamespace(BASE=self.root, STATE=self.root, DATA=self.root,
                                 active=lambda: self.root / 'www', file_hash=backup.digest)
        for sub in ('releases', 'history', 'backups'):
            (self.root/sub).mkdir()

    def test_missing_release_and_duplicates_do_not_consume_slots(self):
        for i, code in enumerate('abbcd'):
            record = self.root/'history'/f'native-{i}.json'
            record.write_text(json.dumps({'commit': code*40}))
            os.utime(record, (10-i, 10-i))
        for code in 'bcde':
            release = self.root/'releases'/(code*40)
            release.mkdir()
            (release/'release.json').touch()
        self.assertEqual(list(retention.expired(self.c)), [self.root/'releases'/('d'*40)])
        self.c.active = lambda: self.root/'releases'/('d'*40)
        self.assertFalse(list(retention.expired(self.c)))

    def test_only_verified_snapshots_count(self):
        for i in range(5):
            folder = self.root/'backups'/f'native-{i}-123456789abc'
            folder.mkdir()
            data = folder/'dump'
            data.write_bytes(b'valid')
            (folder/'manifest.json').write_text(json.dumps(
                {'runtime': 'native', 'sha256': {'dump': backup.digest(data)}}))
            if i == 4:
                data.write_bytes(b'corrupt')
            os.utime(folder, (10+i, 10+i))
        (self.root/'backups'/'native-5-123456789abc').mkdir()
        (self.root/'backups'/'manual').mkdir()
        self.assertEqual(list(retention.expired(self.c)),
                         [self.root/'backups'/'native-0-123456789abc'])

    def test_missing_docker_fails_closed_if_state_remains(self):
        with patch.object(retention.shutil, 'which', return_value=None):
            with self.assertRaises(RuntimeError):
                retention.retire(self.c, {'mysql': str(self.root)})
            with patch.object(retention, 'docker_absent', return_value=True):
                retention.retire(self.c, {'mysql': '/var/lib/docker/volumes/data'})

    def test_interrupted_upload_recovers_existing_snapshot_and_retries_restore(self):
        def restic(*args, **kwargs):
            if args[0] == 'backup':
                raise ConnectionError('lost response')
            if args[0] == 'snapshots':
                return b'[{"id":"original"}]'
        with patch.object(backup, 'STATE', self.root), patch.object(backup, 'capture', return_value={}), \
                patch.object(backup, 'restic', side_effect=restic) as calls, patch.object(backup.time, 'sleep') as wait, \
                patch.object(backup, 'verify', side_effect=[ConnectionError('interrupted restore'), None]) as verify:
            backup.backup()
            self.assertEqual([call.args[0] for call in calls.call_args_list], ['backup', 'snapshots', 'tag', 'forget'])
            self.assertEqual([call.args[0] for call in verify.call_args_list], ['original', 'original'])
            self.assertEqual([call.args[0] for call in wait.call_args_list], [0, 60])

    def test_failed_restore_never_tags_or_prunes(self):
        with patch.object(backup, 'STATE', self.root), patch.object(backup, 'capture', return_value={}), \
                patch.object(backup, 'restic', return_value=b'{"snapshot_id":"abc"}') as restic, \
                patch.object(backup, 'verify', side_effect=RuntimeError('failed')):
            with self.assertRaises(RuntimeError):
                backup.backup()
            self.assertEqual([call.args[0] for call in restic.call_args_list], ['backup'])
            self.assertFalse((self.root/'last-success.json').exists())

    def test_bad_remote_hash_blocks_prepare(self):
        manifest = {'beta': {'sha256': 'wrong'}}

        def restore(*args):
            dest = Path(args[3])
            (dest/'manifest.json').write_text(json.dumps(manifest))
            (dest/'beta.xb.zst').write_bytes(b'tampered')

        with patch.object(backup, 'STATE', self.root), patch.object(backup, 'restic', restore), \
                patch.object(backup, 'prepare') as prepare:
            with self.assertRaisesRegex(RuntimeError, 'checksum'):
                backup.verify('abc', manifest)
            prepare.assert_not_called()
