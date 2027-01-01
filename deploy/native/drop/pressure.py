"""Farm-wide PHP pressure and short-lived per-IP Anubis abandonment tracking."""
import asyncio
import hashlib
import ipaddress
import time
from collections import deque
from contextlib import suppress

from aiohttp import web
from redis.asyncio import Redis
from redis.exceptions import RedisError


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
if event == 'issued' and redis.call('ZCOUNT', key, '(' .. (now - 300), '+inf') == 0 then
    redis.call('ZADD', key, now, now)
    redis.call('EXPIRE', key, 3600)
end
return missed
"""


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
        try:
            ip = ipaddress.ip_address(request.headers.get('X-Real-IP', ''))
            ip = getattr(ip, 'ipv4_mapped', None) or ip
            key = 'abandon:' + hashlib.sha256(ip.packed).hexdigest()
            missed = await asyncio.wait_for(self.abandon(keys=[key], args=[event]), 0.15)
            if event in ('issued', 'solved'):
                self.events[event] += 1
            if event == 'check' and missed >= 3:
                headers['X-CW-Abandoned'] = 'yes'
        except (RedisError, ValueError, asyncio.TimeoutError):
            self.events['errors'] += 1
            if now - self.last_warning >= 60:
                print('Abandonment counter unavailable, skipping escalation', flush=True)
                self.last_warning = now
        return web.Response(status=204, headers=headers)

    async def status(self, request):
        level = self.level(time.monotonic())
        return web.json_response(dict(level=level, hits_capped=len(self.hits), queue=self.depth,
                                      challenge_events=self.events))

    async def monitor(self):
        while True:
            started = time.monotonic()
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
    app.router.add_get('/status', pressure.status)
    return app


if __name__ == '__main__':
    web.run_app(application(), host='127.0.0.1', port=8940, access_log=None)
