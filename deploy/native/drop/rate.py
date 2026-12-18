"""Loopback-only Caddy authorization helper. Never log raw IPs or URLs."""
import asyncio
import hashlib
import ipaddress
import logging
import secrets
import time

from aiohttp import web
from redis.asyncio import Redis
from redis.exceptions import RedisError

# Keeping the newest 1,001 events suffices to decide the threshold exactly.
# Use Redis time and a unique member even for simultaneous requests.
WINDOW = """
local t = redis.call('TIME')
local now = t[1] * 1000000 + t[2]
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now - 3600000000)
redis.call('ZADD', KEYS[1], now, ARGV[1])
redis.call('ZREMRANGEBYRANK', KEYS[1], 0, -1002)
redis.call('EXPIRE', KEYS[1], 3600)
if redis.call('ZCARD', KEYS[1]) <= 1000 then return 0 end
-- The next attempt also counts. Wait until only 999 prior events remain:
-- the second oldest of the 1001 retained events must expire.
local cutoff = redis.call('ZRANGE', KEYS[1], 1, 1, 'WITHSCORES')
return math.ceil((tonumber(cutoff[2]) + 3600000000 - now) / 1000000)
"""


def client_key(address):
    ip = ipaddress.ip_address(address)
    if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped:
        ip = ip.ipv4_mapped
    return 'hour:' + hashlib.sha256(ip.packed).hexdigest()


def application(port=16381):
    app = web.Application()
    db = Redis(host='127.0.0.1', port=port, socket_timeout=.15, socket_connect_timeout=.15)
    record = db.register_script(WINDOW)
    last_error = 0

    async def count(request):
        nonlocal last_error
        try:
            key = client_key(request.headers['X-Real-IP'])
        except (ValueError, KeyError):
            raise web.HTTPBadRequest()
        try:
            retry = await asyncio.wait_for(record(keys=[key], args=[secrets.token_hex(10)]), .4)
        except (RedisError, asyncio.TimeoutError):
            if time.monotonic() - last_error > 30:
                logging.error('Rate Redis unavailable, allowing requests')
                last_error = time.monotonic()
            return web.Response(status=204)
        headers = {'X-CW-Over': 'yes', 'X-CW-Retry': str(retry)} if retry else {}
        return web.Response(status=204, headers=headers)

    async def cleanup(app):
        await db.aclose()

    app.router.add_get('/.within.website/x/cmd/anubis/api/check', count)
    app.on_cleanup.append(cleanup)
    return app


if __name__ == '__main__':
    web.run_app(application(), host='127.0.0.1', port=8925, access_log=None)
