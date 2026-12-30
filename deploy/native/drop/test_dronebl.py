import asyncio
import socket
import unittest
from unittest.mock import patch

import dronebl


class TestDroneBL(unittest.IsolatedAsyncioTestCase):
    def test_names(self):
        self.assertEqual(dronebl.query_name('::ffff:8.8.4.4'), '4.4.8.8.dnsbl.dronebl.org.')
        self.assertEqual(dronebl.query_name('2606:4700:4700::1111'),
                         '1.1.1.1.' + '0.' * 16 + '0.0.7.4.0.0.7.4.6.0.6.2.dnsbl.dronebl.org.')
        self.assertIsNone(dronebl.query_name('127.0.0.1'))

    async def test_lookup(self):
        checker = dronebl.Checker()
        loop = asyncio.get_running_loop()
        with patch.object(loop, 'getaddrinfo') as dns:
            for code in range(1, 21):
                dns.return_value = [(0, 0, 0, '', ('127.0.0.1', 0)),
                                    (0, 0, 0, '', (f'127.0.0.{code}', 0))]
                self.assertEqual(await checker.lookup('8.8.8.8'), code in (3, 8, 9, 10, 11, 14, 17))
            dns.side_effect = socket.gaierror(socket.EAI_NONAME, 'negative')
            self.assertFalse(await checker.lookup('8.8.8.8'))
            dns.reset_mock()
            dns.side_effect = socket.gaierror(socket.EAI_AGAIN, 'temporary')
            replies = await asyncio.gather(*(checker.lookup('8.8.8.8') for _ in range(5)))
            self.assertEqual(replies, [None] * 5)
            dns.assert_awaited_once()
