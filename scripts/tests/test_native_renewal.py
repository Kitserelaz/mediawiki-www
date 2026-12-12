"""Exercise native renewal against disposable paths and a stubbed command runner."""
import hashlib
import importlib.util
import json
from contextlib import nullcontext
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch


ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('native_renewal', ROOT / 'deploy/native/renew.py')
renewal = importlib.util.module_from_spec(spec)
spec.loader.exec_module(renewal)


class NativeRenewalTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        root = Path(temporary.name)
        state, config = root / 'state', root / 'config'
        base = state / 'wildcard'
        live = base / 'acme/live/example.test'
        self.native_tls = config / 'tls'
        self.wildcard_tls = base / 'tls'
        self.haproxy_certs = root / 'haproxy/certs'
        for directory in (live, self.native_tls, self.wildcard_tls, self.haproxy_certs):
            directory.mkdir(parents=True)
        (live / 'fullchain.pem').write_bytes(b'fixture chain\n')
        (live / 'privkey.pem').write_bytes(b'fixture key\n')
        self.destinations = [self.haproxy_certs / name for name in ('admin.pem', 'grafana.pem')]
        self.destinations += [directory / name for directory in (self.wildcard_tls, self.native_tls)
                              for name in ('fullchain.pem', 'privkey.pem')]
        for path in self.destinations:
            path.write_bytes(b'previous fixture\n')
        acme_alias = root / 'letsencrypt'
        acme_alias.symlink_to(base / 'acme', target_is_directory=True)
        haproxy_config = self.haproxy_certs.parent / 'haproxy.cfg'
        patcher = patch.multiple(renewal, CERTBOT_CONFIG=acme_alias, HAPROXY_CONFIG=haproxy_config)
        patcher.start()
        self.addCleanup(patcher.stop)
        self.controller = Mock(STATE=state, CONFIG=config, CONFIG_BASELINE='accepted-native-config.json',
                               CADDY_ADMIN=root / 'caddy.sock')
        self.controller.lock.return_value = nullcontext()
        self.controller.environment.return_value = {'MW_DOMAIN': 'example.test'}
        self.controller.capture_config.return_value = {'unrelated': 'accepted'}
        self.controller.run.return_value = b'{}'
        self.baseline = state / self.controller.CONFIG_BASELINE
        self.approved = {'files': self.controller.capture_config.return_value}
        self.baseline.write_text(json.dumps(self.approved))

    def test_dry_run_calls_only_staging_certbot_with_hooks_disabled(self):
        renewal.renew(self.controller, dry_run=True)
        self.controller.run.assert_called_once()
        args = self.controller.run.call_args.args[0]
        self.assertEqual(args[:2], ['certbot', 'renew'])
        self.assertEqual(args[args.index('--config-dir') + 1], renewal.CERTBOT_CONFIG)
        self.assertIn('--dry-run', args)
        self.assertIn('--no-random-sleep-on-renew', args)
        self.assertIn('--no-directory-hooks', args)
        self.assertEqual(args[args.index('--server') + 1], renewal.STAGING_SERVER)
        for hook in ('--pre-hook', '--post-hook', '--deploy-hook'):
            self.assertEqual(args[args.index(hook) + 1], '/bin/true')
        self.controller.write_json.assert_not_called()
        self.assertEqual(json.loads(self.baseline.read_text()), self.approved)
        self.assertTrue(all(path.read_bytes() == b'previous fixture\n' for path in self.destinations))

    def test_dry_run_reports_an_unwritable_haproxy_directory_before_certbot(self):
        with patch.object(renewal.os, 'access', side_effect=lambda path, mode: path != self.haproxy_certs):
            with self.assertRaisesRegex(RuntimeError, 'cannot write to .*haproxy/certs'):
                renewal.renew(self.controller, dry_run=True)
        self.controller.run.assert_not_called()

    def test_unmounted_certbot_lineage_fails_before_certbot(self):
        with patch.object(renewal, 'CERTBOT_CONFIG', self.native_tls):
            with self.assertRaisesRegex(RuntimeError, 'bind mount'):
                renewal.renew(self.controller)
        self.controller.run.assert_not_called()

    def test_configuration_drift_blocks_certbot(self):
        self.controller.capture_config.return_value[str(renewal.HAPROXY_CONFIG)] = 'unreviewed'
        with self.assertRaisesRegex(RuntimeError, 'configuration drift'):
            renewal.renew(self.controller)
        self.controller.run.assert_not_called()

    @patch.object(renewal.os, 'fchown')
    @patch.object(renewal.grp, 'getgrnam')
    def test_activation_writes_pems_and_updates_only_native_tls_hashes(self, group, chown):
        group.return_value.gr_gid = 42
        self.controller.capture_config.return_value = {'unrelated': 'pending'}
        renewal.renew(self.controller)
        commands = [call.args[0][0] for call in self.controller.run.call_args_list]
        self.assertEqual(commands, ['certbot', 'curl', 'haproxy', 'curl', 'systemctl'])
        caddy_reload = self.controller.run.call_args_list[3]
        self.assertIn('Cache-Control: must-revalidate', caddy_reload.args[0])
        self.assertEqual(caddy_reload.kwargs['data'], b'{}')
        for path in self.destinations:
            expected = {'fullchain.pem': b'fixture chain\n', 'privkey.pem': b'fixture key\n'}
            self.assertEqual(path.read_bytes(), expected.get(path.name, b'fixture chain\nfixture key\n'))
            self.assertEqual(path.stat().st_mode & 0o777, 0o640 if path.parent == self.native_tls else 0o600)
        files = {'unrelated': 'accepted'}
        for path in self.native_tls.iterdir():
            files[str(path)] = hashlib.sha256(path.read_bytes()).hexdigest()
        self.controller.write_json.assert_called_once_with(self.baseline, {'files': files})

    @patch.object(renewal.os, 'fchown')
    @patch.object(renewal.grp, 'getgrnam')
    def test_haproxy_validation_failure_restores_pems_without_reloading(self, group, chown):
        group.return_value.gr_gid = 42
        self.controller.run.side_effect = [None, b'{}', RuntimeError('haproxy failed')]
        with self.assertRaisesRegex(RuntimeError, 'haproxy failed'):
            renewal.renew(self.controller)
        self.assertEqual(self.controller.run.call_count, 3)
        self.controller.write_json.assert_not_called()
        self.assertTrue(all(path.read_bytes() == b'previous fixture\n' for path in self.destinations))

    @patch.object(renewal.os, 'fchown')
    @patch.object(renewal.grp, 'getgrnam')
    def test_additional_domain_uses_its_own_dns_credentials_and_only_reloads_caddy(self, group, chown):
        group.return_value.gr_gid = 42
        domain = 'second.test'
        live = renewal.CERTBOT_CONFIG / 'live' / domain
        live.mkdir()
        for name in ('fullchain.pem', 'privkey.pem'):
            (live / name).write_bytes(b'second certificate fixture\n')
        edge_tls = self.native_tls / domain
        edge_tls.mkdir()
        renewal.renew(self.controller, edge_domain=domain)
        certbot, caddy_config, caddy_reload = self.controller.run.call_args_list
        args = certbot.args[0]
        self.assertEqual(args[args.index('--cert-name') + 1], domain)
        self.assertEqual(args[args.index('--dns-cloudflare-credentials') + 1],
                         self.controller.STATE / 'wildcard' / 'credentials' / f'{domain}.ini')
        self.assertEqual(caddy_config.args[0][-1], 'http://localhost/config/')
        self.assertEqual(caddy_reload.args[0][-1], 'http://localhost/load')
        self.assertTrue(all(path.read_bytes() == b'previous fixture\n' for path in self.destinations))
        self.assertEqual({path.name for path in edge_tls.iterdir()}, {'fullchain.pem', 'privkey.pem'})
    def test_native_unit_allows_the_certificate_writes_under_protect_system(self):
        unit = (ROOT / 'deploy/native/cloudwiki-wildcard-renew.service').read_text().splitlines()
        self.assertIn('ProtectSystem=strict', unit)
        self.assertIn('BindPaths=/var/lib/cloudwiki/wildcard/acme:/etc/letsencrypt', unit)
        writable = next(line.partition('=')[2].split() for line in unit if line.startswith('ReadWritePaths='))
        self.assertEqual(set(writable), {
            '/var/lib/cloudwiki', '/etc/letsencrypt', '/etc/cloudwiki/tls', '/etc/haproxy/certs',
        })
        self.assertFalse(any(line.startswith('ExecStartPost=') for line in unit))


if __name__ == '__main__':
    unittest.main()
