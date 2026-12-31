import re
import unittest

import crawlers


class TestCrawlers(unittest.TestCase):
    def test_reject_invalid_networks(self):
        for prefix in ('0.0.0.0/0', '127.0.0.1/32', '::/0', '10.0.0.0/8'):
            with self.assertRaises(ValueError):
                crawlers.parse('Googlebot', {'prefixes': [{'ipv4Prefix': prefix}]})
        with self.assertRaises(ValueError):
            crawlers.render({'Googlebot': []}, 'bots:\n')

    def test_meta_current_routes_only(self):
        doc = {'data': {'resource': '32934', 'latest_time': 'now', 'prefixes': [
            {'prefix': '8.8.8.0/24', 'timelines': [{'endtime': 'now'}]},
            {'prefix': '8.8.4.0/24', 'timelines': [{'endtime': 'old'}]},
        ]}}
        self.assertEqual(crawlers.parse('meta-webindexer', doc), ['8.8.8.0/24'])

    def test_no_training_or_unverified_exemption(self):
        import json
        names = list(crawlers.FEEDS) + list(crawlers.FIXED)
        policy = crawlers.render({name: ['8.8.8.0/24'] for name in names}, 'bots:\n  - name: hourly-limit')
        self.assertTrue(policy.endswith('  - name: hourly-limit'))
        for line in policy.splitlines()[1:-1]:
            rule = json.loads(line[4:])
            self.assertTrue(rule['remote_addresses'])
            for agent in ('GPTBot', 'ClaudeBot', 'meta-externalagent', 'CCBot', 'Bytespider',
                          'Applebot-Extended', 'Google-Extended', 'FakeGooglebot'):
                self.assertIsNone(re.search(rule['user_agent_regex'], agent + '/1.0'))

    def test_meta_hourly_only(self):
        from pathlib import Path
        networks = {'Googlebot': ['8.8.8.0/24'], 'meta-webindexer': ['192.0.2.64/26']}
        for stem in ('rate', 'recent-changes'):
            base = Path(__file__).with_name(stem + '.yaml').read_text()
            policy = crawlers.render(networks, base)
            self.assertEqual('meta-webindexer' in policy, stem == 'rate')
            self.assertIn('Googlebot', policy)

    def test_policy_refresh_and_rollback(self):
        import tempfile
        from pathlib import Path
        from unittest.mock import call, patch

        with tempfile.TemporaryDirectory() as tmp, patch.object(crawlers, 'FEEDS', {}), \
                patch.object(crawlers.subprocess, 'run') as run, patch.object(crawlers, 'probe') as probe:
            root = Path(tmp)
            bases = {}
            for stem in ('rate', 'recent-changes'):
                base = Path(__file__).with_name(stem + '.yaml').read_text()
                (root / (stem + '-base.yaml')).write_text(base)
                path = root / (stem + '.yaml')
                bases[path] = base
                path.write_text(base)

            probe.side_effect = [None, RuntimeError('RecentChanges probe failed')]
            with self.assertRaises(RuntimeError):
                crawlers.update(root)
            self.assertEqual(probe.call_args_list, [
                call(8926, crawlers.FIXED, 429), call(8928, crawlers.FIXED, 418)])
            for path, base in bases.items():
                self.assertEqual(path.read_text(), base)

            probe.side_effect = None
            crawlers.update(root)
            for path, base in bases.items():
                self.assertEqual(path.read_text(), crawlers.render(crawlers.FIXED, base))
            run.reset_mock()
            crawlers.update(root)
            run.assert_not_called()
            recent = root / 'recent-changes.yaml'
            recent.write_text(bases[recent])
            crawlers.update(root)
            run.assert_called_once_with(['systemctl', 'restart', 'cloudwiki-rate-recent-changes'],
                                        check=True)
