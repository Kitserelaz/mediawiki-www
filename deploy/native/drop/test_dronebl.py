import asyncio
import socket
import unittest
from unittest.mock import patch

import dronebl


class TestDroneBL(unittest.IsolatedAsyncioTestCase):
    def test_names(self):
        self.assertEqual(dronebl.query_name('::ffff:8.8.4.4', 'dnsbl.dronebl.org.'), '4.4.8.8.dnsbl.dronebl.org.')
        self.assertEqual(dronebl.query_name('2606:4700:4700::1111', 'all.s5h.net.'),
                         '1.1.1.1.' + '0.' * 16 + '0.0.7.4.0.0.7.4.6.0.6.2.all.s5h.net.')
        self.assertIsNone(dronebl.query_name('127.0.0.1', 'all.s5h.net.'))

    async def test_lookup(self):
        checker = dronebl.Checker()
        loop = asyncio.get_running_loop()
        with patch.object(loop, 'getaddrinfo') as dns:
            for code in (*range(1, 21), 255):
                dns.return_value = [(0, 0, 0, '', ('127.0.0.1', 0)),
                                    (0, 0, 0, '', (f'127.0.0.{code}', 0))]
                listed = await checker.check_zone('8.8.8.8', 'dnsbl.dronebl.org.')
                self.assertEqual(listed, code in (3, 6, 7, 8, 9, 10, 11, 13, 14, 15, 16, 17), code)
            dns.side_effect = socket.gaierror(socket.EAI_NONAME, 'negative')
            self.assertFalse(await checker.lookup('8.8.8.8'))
            dns.reset_mock()
            dns.side_effect = socket.gaierror(socket.EAI_AGAIN, 'temporary')
            replies = await asyncio.gather(*(checker.lookup('8.8.8.8') for _ in range(5)))
            self.assertEqual(replies, [None] * 5)
            self.assertEqual(dns.await_count, 2)

    async def test_combined(self):
        checker = dronebl.Checker()
        async def answer(name, *args, **kwargs):
            code = s5h if name.endswith('.all.s5h.net.') else drone
            if code is None:
                raise socket.gaierror(socket.EAI_AGAIN, 'temporary')
            return [(0, 0, 0, '', (f'127.0.0.{code}', 0))]

        with patch.object(asyncio.get_running_loop(), 'getaddrinfo', side_effect=answer):
            for drone, s5h, expected in [(1, 2, True), (8, 1, True), (8, 2, True),
                                         (None, 2, True), (3, None, True), (2, 3, False)]:
                self.assertIs(await checker.lookup('8.8.8.8'), expected)
        self.assertEqual(checker.s5h_only, 1)

    async def test_slow_provider(self):
        async def slow(name, zone):
            if zone == 'all.s5h.net.':
                await asyncio.sleep(2)
            return True
        with patch.object(dronebl, 'resolve', side_effect=slow):
            self.assertTrue(await asyncio.wait_for(dronebl.Checker().lookup('8.8.8.8'), 1))
