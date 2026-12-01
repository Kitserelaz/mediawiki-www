#!/usr/bin/env python3
"""Send Cloudflare purges for Beta hostnames from a systemd socket."""
import json
import os
from pathlib import Path
import re
import sys
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

BETA_HOST = re.compile(r'[a-z0-9][a-z0-9-]{0,56}--beta[.]cloudwiki[.]us')
MAX_REQUEST_BYTES = 65536


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def validate(payload):
    if not isinstance(payload, dict) or len(payload) != 1:
        raise ValueError('Expected one purge type')
    kind, values = next(iter(payload.items()))
    if kind not in ('hosts', 'files') or not isinstance(values, list) or not 1 <= len(values) <= 30:
        raise ValueError('Invalid purge list')
    for value in values:
        if not isinstance(value, str) or not value.isascii() or any(char.isspace() or ord(char) < 33 for char in value):
            raise ValueError('Invalid purge target')
        if kind == 'hosts' and BETA_HOST.fullmatch(value):
            continue
        if kind == 'files':
            url = urlsplit(value)
            if url.scheme == 'https' and BETA_HOST.fullmatch(url.netloc) and url.path and not url.fragment:
                continue
        raise ValueError('Expected a Beta purge target')
    return payload


def main():
    try:
        line = sys.stdin.buffer.readline(MAX_REQUEST_BYTES + 1)
        if len(line) > MAX_REQUEST_BYTES or not line.endswith(b'\n'):
            raise ValueError('Invalid request length')
        payload = validate(json.loads(line))
        zone = os.environ['CLOUDFLARE_ZONE']
        if not re.fullmatch(r'[a-f0-9]{32}', zone):
            raise ValueError('Invalid Cloudflare zone')
        token = (Path(os.environ['CREDENTIALS_DIRECTORY']) / 'cloudflare-token').read_text().strip()
        if not token or any(c.isspace() for c in token):
            raise ValueError('Invalid Cloudflare credential')
        request = Request(
            f'https://api.cloudflare.com/client/v4/zones/{zone}/purge_cache',
            data=json.dumps(payload).encode(),
            headers={'Authorization': 'Bearer ' + token, 'Content-Type': 'application/json'},
        )
        with build_opener(NoRedirect()).open(request, timeout=8) as response:
            if json.load(response).get('success') is not True:
                raise RuntimeError('Cloudflare rejected purge')
    except Exception as error:
        print(f'Beta Cloudflare purge failed: {type(error).__name__}', file=sys.stderr)
        print('ERROR')
        return 1
    print('OK')
    return 0


if __name__ == '__main__':
    sys.exit(main())
