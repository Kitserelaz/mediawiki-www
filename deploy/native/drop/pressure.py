"""Single-process rolling count for wiki PHP routes. No request identities retained."""
import asyncio
import time
from collections import deque
from contextlib import suppress

from aiohttp import web


class Pressure:
    def __init__(self):
        # At saturation only the newest 1201 timestamps can affect a decision.
        self.hits = deque(maxlen=1201)
        self.since = self.last = None
        self.depth = None
        self.previous = 0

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
        self.hits.append(now)
        level = self.level(now)
        return web.Response(status=204, headers={'X-CW-Level': str(level)})

    async def status(self, request):
        level = self.level(time.monotonic())
        return web.json_response(dict(level=level, hits_capped=len(self.hits), queue=self.depth))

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


def application():
    pressure = Pressure()
    app = web.Application()
    app.cleanup_ctx.append(pressure.sampler)
    app.router.add_get('/check', pressure.check)
    app.router.add_get('/status', pressure.status)
    return app


if __name__ == '__main__':
    web.run_app(application(), host='127.0.0.1', port=8940, access_log=None)
