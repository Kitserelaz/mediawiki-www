"""Loopback Caddy forward_auth endpoint for login requests only."""
import asyncio
import ipaddress
import logging
import socket
import time

DRONEBL = 'dnsbl.dronebl.org.'
S5H = 'all.s5h.net.'
ZONES = {
    DRONEBL: {f'127.0.0.{n}' for n in (3, 6, 7, 8, 9, 10, 11, 13, 14, 15, 16, 17)},
    S5H: {'127.0.0.2'},
}


def query_name(address, zone):
    ip = ipaddress.ip_address(address)
    if ip.version == 6 and ip.ipv4_mapped:
        ip = ip.ipv4_mapped
    if not ip.is_global or ip.is_multicast:
        return None
    return ip.reverse_pointer.rsplit('.', 2)[0] + '.' + zone


async def resolve(name, zone):
    # systemd-resolved caches both positive and negative replies by DNS TTL.
    try:
        answers = await asyncio.get_running_loop().getaddrinfo(
            name, None, family=socket.AF_INET, type=socket.SOCK_STREAM)
    except socket.gaierror as exc:
        return False if exc.errno == socket.EAI_NONAME else None
    except OSError:
        return None
    return any(answer[4][0] in ZONES[zone] for answer in answers)


class Checker:
    def __init__(self):
        self.pending = {zone: {} for zone in ZONES}
        self.last_warning = {zone: -60 for zone in ZONES}
        self.s5h_only = 0
        self.last_report = time.monotonic()

    async def lookup(self, address):
        drone, s5h = await asyncio.gather(
            self.check_zone(address, DRONEBL), self.check_zone(address, S5H))
        if s5h and drone is False:
            self.s5h_only += 1
        now = time.monotonic()
        if now - self.last_report >= 3600:
            logging.info('S5H-only login requests since last report: %d', self.s5h_only)
            self.last_report, self.s5h_only = now, 0
        if drone or s5h:
            return True
        return None if drone is None or s5h is None else False

    async def check_zone(self, address, zone):
        try:
            name = query_name(address, zone)
        except ValueError:
            return False
        if not name:
            return False
        pending = self.pending[zone]
        if name not in pending and len(pending) < 32:
            task = asyncio.create_task(resolve(name, zone))
            pending[name] = task
            task.add_done_callback(lambda _: pending.pop(name))
        result = None
        if name in pending:
            try:
                result = await asyncio.wait_for(asyncio.shield(pending[name]), 0.6)
            except asyncio.TimeoutError:
                pass
        now = time.monotonic()
        if result is None and now - self.last_warning[zone] >= 60:
            logging.warning('%s unavailable, skipping this provider', zone)
            self.last_warning[zone] = now
        return result


def app(lookup):
    from aiohttp import web

    async def check(request):
        listed = await lookup(request.headers.get('X-Real-IP', ''))
        return web.Response(status=204, headers={'X-CW-Listed': 'yes'} if listed else {})

    application = web.Application()
    application.router.add_get('/check', check)
    return application


if __name__ == '__main__':
    from aiohttp import web
    logging.basicConfig(level=logging.INFO)
    web.run_app(app(Checker().lookup), host='127.0.0.1', port=8934, access_log=None)
