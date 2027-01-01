"""Farm-wide PHP pressure and short-lived per-IP Anubis abandonment tracking."""
import asyncio
import hashlib
import hmac
import ipaddress
import secrets
import time
from collections import OrderedDict, deque
from contextlib import suppress

from aiohttp import web
from redis.asyncio import Redis
from redis.exceptions import RedisError
from page_policy import PagePolicy


# One sorted set per canonical IP across all wikis. Scores are issuance times.
# Redis serializes concurrent events and uses its own clock for all workers.
ABANDON = """
local key, event = KEYS[1], ARGV[1]
local now = tonumber(redis.call('TIME')[1])
if event == 'solved' then
    redis.call('DEL', key)
    return 0
end
redis.call('ZREMRANGEBYSCORE', key, '-inf', now - 3600)
local missed = redis.call('ZCOUNT', key, '-inf', now - 300)
if event == 'returned' then
    redis.call('ZREM', key, ARGV[2])
elseif (event == 'issued' or (event == 'cookie' and missed < 3)) and
       redis.call('ZCOUNT', key, '(' .. (now - 300), '+inf') == 0 then
    redis.call('ZADD', key, now, event == 'cookie' and ARGV[2] or now)
    redis.call('EXPIRE', key, 3600)
end
return missed
"""

COOKIE = '__Host-cw-browser'
VERIFY = '/.within.website/cw-cookie/verify'
PRIVATE = {'Cache-Control': 'private, no-store', 'Referrer-Policy': 'no-referrer'}


def canonical_ip(request):
    ip = ipaddress.ip_address(request.headers.get('X-Real-IP', ''))
    return getattr(ip, 'ipv4_mapped', None) or ip


class Pressure:
    def __init__(self, redis_port=16381):
        # At saturation only the newest 1201 timestamps can affect a decision.
        self.hits = deque(maxlen=1201)
        self.since = self.last = None
        self.depth = None
        self.previous = 0
        self.db = Redis(host='127.0.0.1', port=redis_port, socket_timeout=0.1,
                        socket_connect_timeout=0.1, max_connections=64)
        self.abandon = self.db.register_script(ABANDON)
        self.last_warning = -60
        self.events = {'issued': 0, 'solved': 0, 'errors': 0}
        self.cookie_stats = {'issued': 0, 'returned': 0, 'failed': 0}
        self.secret = secrets.token_bytes(32)
        self.pending = OrderedDict()
        self.policy = PagePolicy()
        self.policy.refresh()

    async def page(self, request):
        kind = self.policy.classify(request.host.lower(), request.headers['X-CW-Return'],
                                    request.headers['X-CW-Method'], canonical_ip(request),
                                    request.headers.get('User-Agent', ''))
        return web.Response(status=204, headers={'X-CW-Page': kind} if kind else {})

    def sample(self, now, depth):
        if depth is None or depth <= 10:
            self.since = None
        elif self.since is None or now - self.last > 1.5:
            self.since = now
        self.last, self.depth = now, depth

    def level(self, now):
        while self.hits and self.hits[0] <= now - 60:
            self.hits.popleft()
        busy = (self.since is not None and now - self.last <= 1.5
                and self.last - self.since >= 5)
        return max(2 if busy else 0, sum(len(self.hits) > n for n in (600, 900, 1200)))

    async def check(self, request):
        now = time.monotonic()
        event = request.headers.get('X-CW-Event', 'check')
        headers = {}
        if event == 'check':
            self.hits.append(now)
            headers['X-CW-Level'] = str(self.level(now))
        if await self.track(request, event) >= 3 and event == 'check':
            headers['X-CW-Abandoned'] = 'yes'
        return web.Response(status=204, headers=headers)

    async def track(self, request, event, ticket=''):
        now = time.monotonic()
        try:
            ip = canonical_ip(request)
            key = 'abandon:' + hashlib.sha256(ip.packed).hexdigest()
            missed = await asyncio.wait_for(self.abandon(keys=[key], args=[event, ticket]), 0.15)
            if event in ('issued', 'solved'):
                self.events[event] += 1
            return missed
        except (RedisError, ValueError, asyncio.TimeoutError):
            self.events['errors'] += 1
            if now - self.last_warning >= 60:
                print('Abandonment counter unavailable, skipping escalation', flush=True)
                self.last_warning = now
            return 0

    def visit_cookie(self, audience, phase, expires):
        payload = f'{phase}.{expires}'
        msg = f'visit-v1\n{audience}\n{payload}'.encode()
        return payload + '.' + hmac.digest(self.secret, msg, 'sha256').hex()

    def redirect(self, audience, location, phase):
        ttl = 120 if phase == 'probe' else 86400
        response = web.Response(status=307 if phase == 'probe' else 302,
                                headers={**PRIVATE, 'Location': location})
        value = self.visit_cookie(audience, phase, int(time.time()) + ttl)
        response.set_cookie(COOKIE, value, max_age=ttl, secure=True, httponly=True,
                            samesite='Lax', path='/')
        return response

    def prune(self):
        now = time.monotonic()
        while self.pending and next(iter(self.pending.values()))[0] <= now:
            self.pending.popitem(last=False)

    async def browser(self, request):
        # Only Caddy supplies the destination. A verification request can never
        # choose a redirect URL or retrieve a destination for another host/IP.
        audience = f'{request.host.lower()}\n{canonical_ip(request)}'
        cookie = request.cookies.get(COOKIE, '')
        phase, _, rest = cookie.partition('.')
        expiry = rest.partition('.')[0]
        now = int(time.time())
        valid = (phase in ('probe', 'clear') and cookie.isascii() and len(expiry) == 10
                 and expiry.isdigit() and now < int(expiry)
                 and hmac.compare_digest(cookie, self.visit_cookie(audience, phase, expiry)))
        self.prune()
        if request.path == VERIFY:
            ticket = request.query.get('id', '')
            entry = self.pending.get(ticket)
            if not valid or not entry or entry[1] != audience:
                self.cookie_stats['failed'] += 1
                return web.Response(status=403, headers=PRIVATE,
                                    text='Enable cookies and retry from the original wiki page.')
            del self.pending[ticket]
            await self.track(request, 'returned', ticket)
            self.cookie_stats['returned'] += 1
            return self.redirect(audience, entry[2], 'clear')

        if valid and phase == 'clear':
            return web.Response(status=204)
        dest = request.headers.get('X-CW-Return', '')
        if (not dest.startswith('/') or dest.startswith('//') or '\\' in dest
                or not dest.isascii() or not dest.isprintable() or len(dest) > 8192):
            return web.Response(status=400, headers=PRIVATE)
        ticket = secrets.token_urlsafe(24)
        if await self.track(request, 'cookie', ticket) >= 3:
            # Leave the stronger page gate in charge.
            return web.Response(status=204)
        if len(self.pending) >= 2048:
            self.pending.popitem(last=False)
        self.pending[ticket] = (time.monotonic() + 120, audience, dest)
        self.cookie_stats['issued'] += 1
        return self.redirect(audience, VERIFY + '?id=' + ticket, 'probe')

    async def status(self, request):
        level = self.level(time.monotonic())
        return web.json_response(dict(level=level, hits_capped=len(self.hits), queue=self.depth,
                                      challenge_events=self.events, cookie_checks=self.cookie_stats))

    async def monitor(self):
        next_refresh = 0
        while True:
            started = time.monotonic()
            self.prune()
            if started >= next_refresh:
                try:
                    self.policy.refresh()
                except (OSError, ValueError, KeyError, TypeError):
                    print('Keeping last known page policy after refresh error', flush=True)
                next_refresh = started + 30
            depth = None
            try:
                proc = await asyncio.create_subprocess_exec(
                    '/usr/bin/ss', '-xlnH', 'src', '/run/cloudwiki-php/wiki.sock',
                    stdout=asyncio.subprocess.PIPE)
                try:
                    output, _ = await asyncio.wait_for(proc.communicate(), 0.8)
                    depth = int(output.split()[2])
                finally:
                    if proc.returncode is None:
                        proc.kill()
                        await proc.wait()
            except (OSError, IndexError, ValueError, asyncio.TimeoutError):
                pass
            now = time.monotonic()
            self.sample(now, depth)
            level = self.level(now)
            if level != self.previous:
                print(f'level={level} hits_capped={len(self.hits)} queue={depth}', flush=True)
                self.previous = level
            await asyncio.sleep(max(0, started + 1 - now))

    async def sampler(self, app):
        task = asyncio.create_task(self.monitor())
        yield
        task.cancel()
        with suppress(asyncio.CancelledError):
            await task
        await self.db.aclose()


def application(redis_port=16381):
    pressure = Pressure(redis_port)
    app = web.Application()
    app.cleanup_ctx.append(pressure.sampler)
    app.router.add_get('/check', pressure.check)
    app.router.add_get('/page', pressure.page)
    app.router.add_get('/cookie/start', pressure.browser)
    app.router.add_get(VERIFY, pressure.browser)
    app.router.add_get('/status', pressure.status)
    return app


if __name__ == '__main__':
    web.run_app(application(), host='127.0.0.1', port=8940, access_log=None)
