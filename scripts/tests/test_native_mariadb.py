"""Native MariaDB branch guard and unattended patch restart behavior."""
from importlib.util import module_from_spec, spec_from_file_location
from pathlib import Path
import unittest
from unittest.mock import Mock, patch

NATIVE = Path(__file__).resolve().parents[2] / 'deploy/native'


def load(name):
    spec = spec_from_file_location(name, NATIVE / (name + '.py'))
    module = module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


installer = load('install')
hook = load('cloudwiki-mariadb-refresh')


class MariaDBTest(unittest.TestCase):
    def test_existing_11_requires_maintenance(self):
        with patch.object(installer, 'Path'), patch.object(installer.c, 'run', return_value=b'Ver 11.8.6'):
            with self.assertRaisesRegex(RuntimeError, 'Migrate existing'):
                installer.check_database_host()

    def test_skip_inactive_and_current_instances(self):
        with patch.object(hook, 'stale', return_value=False), patch.object(hook, 'refresh') as refresh:
            hook.main()
            refresh.assert_not_called()

    def test_refuse_unplanned_major(self):
        with patch.object(hook, 'stale', return_value=True), \
                patch.object(hook.subprocess, 'check_output', return_value=b'Ver 12.4.0'):
            with self.assertRaisesRegex(RuntimeError, 'branch'):
                hook.main()

    def test_only_resume_active_writers_after_readiness(self):
        maintenance = Mock()
        with patch.object(hook, 'active', side_effect=lambda unit: unit == 'cloudwiki-php.service'), \
                patch.object(hook.subprocess, 'run') as run, patch.object(hook, 'ready') as ready:
            hook.refresh('cloudwiki', maintenance)
            self.assertEqual([call.args[0] for call in run.call_args_list], [
                ['systemctl', 'stop', 'cloudwiki-php.service'],
                ['systemctl', 'restart', 'cloudwiki-mariadb.service'],
                ['systemctl', 'start', 'cloudwiki-php.service'],
            ])
            maintenance.assert_called_with(False)
            maintenance.reset_mock()
            ready.side_effect = RuntimeError('not ready')
            with self.assertRaisesRegex(RuntimeError, 'not ready'):
                hook.refresh('cloudwiki', maintenance)
            maintenance.assert_called_once_with(True)
            run.assert_called_with(['systemctl', 'restart', 'cloudwiki-mariadb.service'], check=True)
