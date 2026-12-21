"""Exercise native PHP provisioning without writing host APT or systemd files."""
import hashlib
import importlib.util
import os
from pathlib import Path
import re
import subprocess
import tempfile
import unittest
from unittest.mock import patch

NATIVE = Path(__file__).resolve().parents[2] / 'deploy/native'
spec = importlib.util.spec_from_file_location('installer', NATIVE / 'install.py')
installer = importlib.util.module_from_spec(spec)
spec.loader.exec_module(installer)


class NativePHPTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)

    def test_provisioning_order_and_policy(self):
        def path(name):
            return self.root / str(name).lstrip('/')

        def write(name, *args):
            installer.write(path(name), *args)

        write('/etc/os-release', 'VERSION_CODENAME=resolute\n')
        write('/usr/sbin/policy-rc.d', 'original', 0o755)
        write('/etc/apparmor.d/mariadbd', 'existing profile')
        calls = []

        def run(args, **kw):
            calls.append(args)
            return b'key'

        def candidates():
            self.assertTrue(path('/etc/apt/sources.list.d/cloudwiki-php.sources').exists())
            self.assertEqual(calls[-1][-1], 'update')
            calls.append(['checked'])

        with patch.object(installer, 'Path', path), patch.object(installer.c, 'run', run), \
                patch.object(installer, 'check_database_host'), \
                patch.object(installer, 'check_mariadb_candidates') as check_db, \
                patch.object(installer, 'MARIADB_KEY_SHA256', hashlib.sha256(b'key').hexdigest()), \
                patch.object(installer, 'check_php_candidates', candidates), \
                patch.object(installer, 'SURY_KEY_SHA256', hashlib.sha256(b'key').hexdigest()):
            installer.packages()
            check_db.assert_called_once()
        self.assertEqual(path('/usr/sbin/policy-rc.d').read_text(), 'original')
        php = next(c for c in calls if 'php8.5-fpm' in c)
        self.assertIn('unattended-upgrades', php)
        self.assertTrue(set(installer.MARIADB_PACKAGES).issubset(php))
        dbpins = path('/etc/apt/preferences.d/cloudwiki-mariadb.pref').read_text()
        self.assertIn('Pin: version 1:12.3.*', dbpins)
        self.assertIn('Pin: version *\nPin-Priority: -1', dbpins)
        self.assertNotIn('@PACKAGES@', dbpins)
        self.assertIn('site=deb.mariadb.org', path('/etc/apt/apt.conf.d/53cloudwiki-mariadb').read_text())
        self.assertIn(['systemctl', 'mask', 'mariadb.service', 'mariadb.socket'], calls)
        self.assertTrue(path('/usr/local/sbin/cloudwiki-mariadb-refresh').exists())
        self.assertLess(calls.index(['checked']), calls.index(php))
        pins = path('/etc/apt/preferences.d/cloudwiki-php').read_text()
        self.assertEqual(set(pins.splitlines()[0].split()[1:]), set(installer.SURY_PACKAGES))
        self.assertIn('Package: *\nPin: origin packages.sury.org\nPin-Priority: -1', pins)
        self.assertIn('Signed-By: ' + str(path('/etc/apt/keyrings/cloudwiki-sury.gpg')),
                      path('/etc/apt/sources.list.d/cloudwiki-php.sources').read_text())
        policy = path('/etc/apt/apt.conf.d/52cloudwiki-php').read_text()
        self.assertIn('site=packages.sury.org', policy)
        self.assertIn('APT::Periodic::Unattended-Upgrade "1"', policy)
        patterns = re.findall(r'"(\^[^"]+)"', policy)
        for name in ['php8.6-cli', 'php8.4', 'libapache2-mod-php8.6']:
            self.assertTrue(any(re.match(p, name) for p in patterns))
        for name in installer.SURY_PACKAGES:
            self.assertFalse(any(re.match(p, name) for p in patterns))
        self.assertIn(['systemctl', 'enable', '--now', 'apt-daily.timer',
                       'apt-daily-upgrade.timer', 'unattended-upgrades.service'], calls)

    def test_refresh_retries_and_skips_stopped_units(self):
        hook = (NATIVE / 'cloudwiki-php-refresh').read_text()
        hook = hook.replace('/var/lib/cloudwiki-php-refresh', '.').replace('/usr/sbin/php-fpm8.5', 'true')
        (self.root / 'hook').write_text(hook)
        for name, script in {
            'dpkg-query': 'echo "$VERSION"',
            'php8.5': 'exit 0',
            'sleep': 'exit 0',
            'curl': """echo '{"query":{"general":{"generator":"MediaWiki"}}}'; exit "$FAIL" """,
            'systemctl': 'if [ "$1" = is-active ]; then [ "$3" = cloudwiki-php.service ]; else echo "$*" >> calls; fi',
        }.items():
            exe = self.root / name
            exe.write_text('#!/bin/sh\n' + script + '\n')
            exe.chmod(0o755)

        def run(version, *args, fail='0'):
            env = dict(os.environ, VERSION=version, FAIL=fail, PATH=str(self.root)+':'+os.environ['PATH'])
            return subprocess.run(['bash', 'hook', *args], cwd=self.root, env=env,
                                  capture_output=True, check=True)

        run('old', '--initialize')
        run('old')
        run('new', '--initialize')
        self.assertFalse((self.root / 'calls').exists())
        with self.assertRaises(subprocess.CalledProcessError):
            run('new', fail='1')
        self.assertEqual((self.root / 'applied').read_text(), 'old\n')
        run('new')
        run('new')
        self.assertEqual((self.root / 'calls').read_text().splitlines(),
                         ['try-restart cloudwiki-php.service'] * 2)
