import json
import time
import unittest

import refresh


class TestDrop(unittest.TestCase):
    def test_supplement(self):
        from ipaddress import ip_network
        drop = {ip_network('8.8.8.0/24'), ip_network('2600::/32')}
        rows = [{'ipAddress': ip, 'abuseConfidenceScore': score} for ip, score in [
            ('8.8.8.8', 100), ('2600::1', 100), ('192.0.2.10', 100), ('1.1.1.1', 99),
            ('9.9.9.9', 100), ('9.9.9.9', 100), ('2601::1', 100), ('1.0.0.1', 100)]]
        self.assertEqual(refresh.supplement(drop, rows, 4),
                         drop | {ip_network('9.9.9.9'), ip_network('2601::1')})
        self.assertEqual(len(drop), 2)
        with self.assertRaises(ValueError):
            refresh.supplement(drop, rows[:4], 4)

    def test_account_quota(self):
        from unittest.mock import patch
        from ipaddress import ip_network
        settings = {'account': 'a' * 32, 'list': 'b' * 32, 'abuseipdb': True}
        inventory = {'result': [{'id': settings['list'], 'num_items': 2},
                                {'id': 'other', 'num_items': 9998}]}
        meta = {'result': {'name': 'spamhaus_drop', 'kind': 'ip'}}
        page = {'result': [{'ip': '8.8.8.0/24'}, {'ip': '9.9.9.9'}]}
        rows = [{'ipAddress': ip, 'abuseConfidenceScore': 100} for ip in ('9.9.9.9', '1.1.1.1')]
        with patch.object(refresh, 'abuse_feed', return_value=rows), patch.object(
                refresh, 'api', side_effect=[meta, inventory, page]) as api:
            refresh.sync([ip_network('8.8.8.0/24')], settings)
            self.assertEqual(api.call_count, 3)

    def test_validation(self):
        nets = [f'2600:{i}::/32' for i in range(10)]
        def feed(items):
            return '\n'.join(json.dumps({'cidr': n}) for n in items) + '\n' + json.dumps(
                {'type': 'metadata', 'records': 10, 'timestamp': time.time()})
        self.assertEqual(len(refresh.parse(feed(nets), 6)), 10)
        for bad in [nets[:-1], nets[:9] + ['::/0'], nets[:9] + ['8.8.8.0/24']]:
            with self.assertRaises(ValueError):
                refresh.parse(feed(bad), 6)

    def test_stale_family(self):
        from unittest.mock import patch
        old = [f'2600:{i}::/32' for i in range(1, 11)]
        new = old[1:] + ['2600:11::/32']
        def feed(ranges, days):
            return '\n'.join(json.dumps({'cidr': n}) for n in ranges) + '\n' + json.dumps(
                {'type': 'metadata', 'records': len(ranges), 'timestamp': time.time() - days * 86400})
        with patch.object(refresh, 'POLICY') as policy:
            policy.read_text.return_value = refresh.render(['8.8.8.0/24'] + old)[0]
            self.assertEqual([str(n) for n in refresh.parse(feed(new, 8), 6)], old)
            v4 = [f'8.8.{i}.0/24' for i in range(100)]
            self.assertEqual([str(n) for n in refresh.parse(feed(v4, 1), 4)], v4)
            with self.assertRaises(ValueError):
                refresh.parse(feed(new[:-1] + ['::/0'], 8), 6)
            policy.read_text.return_value = refresh.render(old[:1])[0]
            with self.assertRaises(ValueError):
                refresh.parse(feed(new, 8), 6)
            policy.read_text.side_effect = FileNotFoundError
            with self.assertRaises(FileNotFoundError):
                refresh.parse(feed(new, 8), 6)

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

    def test_trusted_zone_only(self):
        _, origin = refresh.render(['8.8.8.0/24'])
        self.assertNotIn('remote_ip', origin)
        _, edge = refresh.render(['8.8.8.0/24'], ['173.245.48.0/20'])
        self.assertIn('not {\n        host nozomi.wiki *.nozomi.wiki\n'
                      '        remote_ip 173.245.48.0/20\n'
                      '        header CF-Connecting-IP *\n    }', edge)

    def test_sync(self):
        from unittest.mock import patch
        import ipaddress
        settings = {'account': 'a' * 32, 'list': 'b' * 32}
        nets = [ipaddress.ip_network(s) for s in ['8.8.8.0/24', '2600::/32']]
        meta = {'result': {'name': 'spamhaus_drop', 'kind': 'ip'}}
        page = {'result': [{'ip': str(nets[0])}], 'result_info': {'cursors': {'after': 'next'}}}
        last = {'result': [{'ip': str(nets[1])}]}
        with patch.object(refresh, 'api', side_effect=[meta, page, last]) as api:
            refresh.sync(nets, settings)
            self.assertEqual(api.call_count, 3)
            self.assertIn('cursor=next', api.call_args.args[0])
        with patch.object(refresh.time, 'sleep'), patch.object(refresh, 'api', side_effect=[
                meta, last, {'result': {'operation_id': 'test'}},
                {'result': {'status': 'completed'}}, page, last]) as api:
            refresh.sync(nets + nets, settings)
            self.assertEqual(len(api.call_args_list[2].args[1]), 2)
        with patch.object(refresh, 'api', return_value=meta) as api:
            with self.assertRaises(ValueError):
                refresh.sync([], settings)
            self.assertEqual(api.call_count, 1)
