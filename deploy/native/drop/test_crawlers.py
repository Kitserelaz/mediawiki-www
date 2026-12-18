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
