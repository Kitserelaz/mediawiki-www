"""Loopback Caddy forward_auth endpoint for login requests only."""
import asyncio
import ipaddress
import logging
import socket
import time

LISTED = {f'127.0.0.{n}' for n in (3, 8, 9, 10, 11, 14, 17)}


def query_name(address):
    ip = ipaddress.ip_address(address)
    if ip.version == 6 and ip.ipv4_mapped:
        ip = ip.ipv4_mapped
    if not ip.is_global or ip.is_multicast:
        return None
    return ip.reverse_pointer.rsplit('.', 2)[0] + '.dnsbl.dronebl.org.'


async def resolve(name):
    # systemd-resolved caches both positive and negative replies by DNS TTL.
    try:
        answers = await asyncio.get_running_loop().getaddrinfo(
            name, None, family=socket.AF_INET, type=socket.SOCK_STREAM)
    except socket.gaierror as exc:
        return False if exc.errno == socket.EAI_NONAME else None
    return any(answer[4][0] in LISTED for answer in answers)


class Checker:
    def __init__(self):
        self.pending = {}

    async def lookup(self, address):
        try:
            name = query_name(address)
        except ValueError:
            return False
        if not name:
            return False
        if name not in self.pending:
            if len(self.pending) >= 32:
                return None
            task = asyncio.create_task(resolve(name))
            self.pending[name] = task
            task.add_done_callback(lambda _: self.pending.pop(name))
        try:
            # Share in-flight queries and bound login latency during DNS outages.
            return await asyncio.wait_for(asyncio.shield(self.pending[name]), 0.6)
        except (asyncio.TimeoutError, OSError):
            return None


def app(lookup):
    from aiohttp import web
    last_warning = -60

    async def check(request):
        nonlocal last_warning
        listed = await lookup(request.headers.get('X-Real-IP', ''))
        if listed is None and time.monotonic() - last_warning >= 60:
            logging.warning('DroneBL unavailable, allowing login')
            last_warning = time.monotonic()
        return web.Response(status=204, headers={'X-CW-Listed': 'yes'} if listed else {})

    application = web.Application()
    application.router.add_get('/check', check)
    return application


if __name__ == '__main__':
    from aiohttp import web
    web.run_app(app(Checker().lookup), host='127.0.0.1', port=8934, access_log=None)
