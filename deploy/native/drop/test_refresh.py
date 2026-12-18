import json
import time
import unittest

import refresh


class TestDrop(unittest.TestCase):
    def test_validation(self):
        nets = [f'2600:{i}::/32' for i in range(10)]
        def feed(items):
            return '\n'.join(json.dumps({'cidr': n}) for n in items) + '\n' + json.dumps(
                {'type': 'metadata', 'records': 10, 'timestamp': time.time()})
        self.assertEqual(len(refresh.parse(feed(nets), 6)), 10)
        for bad in [nets[:-1], nets[:9] + ['::/0'], nets[:9] + ['8.8.8.0/24']]:
            with self.assertRaises(ValueError):
                refresh.parse(feed(bad), 6)

    def test_policy(self):
        ranges = ['8.8.8.0/24', '2600:1::/32']
        policy, config = refresh.render(ranges)
        rules = json.loads(policy)['bots']
        self.assertEqual([r['action'] for r in rules], ['CHALLENGE', 'ALLOW'])
        self.assertEqual(json.loads(policy)['status_codes']['CHALLENGE'], 401)
        self.assertEqual(rules[0]['challenge'], {'algorithm': 'fast', 'difficulty': 4})
        self.assertIn('reverse_proxy /.within.website/x/cmd/anubis/*', config)
        self.assertIn('{http.request.cookie.cw-anubis-auth}', config)
        self.assertEqual(rules[0]['remote_addresses'], ranges)
        self.assertIn('client_ip ' + ' '.join(ranges), config)
        self.assertIn('header_up X-Real-IP {client_ip}', config)
