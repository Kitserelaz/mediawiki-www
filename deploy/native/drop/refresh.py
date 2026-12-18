"""Generate both filters from the same Spamhaus DROP snapshot."""
import ipaddress
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
import urllib.request

ROOT = Path('/var/lib/cloudwiki-drop')
POLICY = ROOT / 'policy.yaml'
FILTER = ROOT / 'check.caddy'


def parse(data, version):
    rows = [json.loads(line) for line in data.splitlines() if line.strip()]
    meta = rows.pop()
    if (meta['type'] != 'metadata' or meta['records'] != len(rows)
            or not -3600 < time.time() - meta['timestamp'] < 7 * 86400
            or not (100 if version == 4 else 10) <= len(rows) <= 20000):
        raise ValueError('Invalid, incomplete or stale DROP feed')
    nets = [ipaddress.ip_network(row['cidr']) for row in rows]
    if any(n.version != version or n.prefixlen < (8 if version == 4 else 16)
           or not n.is_global for n in nets):
        raise ValueError('Unexpected DROP range')
    return nets


def render(nets):
    ranges = [str(n) for n in nets]
    policy = {'bots': [
        {'name': 'spamhaus-drop', 'remote_addresses': ranges, 'action': 'CHALLENGE',
         'challenge': {'algorithm': 'fast', 'difficulty': 4}},
        {'name': 'otherwise', 'path_regex': '^/', 'action': 'ALLOW'}],
        'status_codes': {'DENY': 403, 'CHALLENGE': 401}}
    # An inline non-2xx page keeps the original URL and prevents forward_auth
    # from treating an unsolved challenge as success. Never send wiki cookies.
    headers = """        header_up -*
        header_up Host {host}
        header_up X-Real-IP {client_ip}
        header_up User-Agent {http.request.header.User-Agent}
        header_up Cookie "cw-anubis-auth={http.request.cookie.cw-anubis-auth}; cw-anubis-cookie-verification={http.request.cookie.cw-anubis-cookie-verification}"
        header_down Cache-Control "private, no-store"\
"""
    config = """@dropCandidate client_ip %s
route @dropCandidate {
    reverse_proxy /.within.website/x/cmd/anubis/* 127.0.0.1:8923 {
%s
        header_down Location "^https?://[^/]+(/.*)$" "https://{host}$1"
    }
    forward_auth 127.0.0.1:8923 {
        uri /check?
%s
    }
}
""" % (' '.join(ranges), headers, headers)
    return json.dumps(policy, indent=2), config


def write(path, text):
    with tempfile.NamedTemporaryFile('w', dir=ROOT, delete=False) as f:
        f.write(text)
        os.fchmod(f.fileno(), 0o644)
    os.replace(f.name, path)


def check(nets):
    for ip, expected in [(str(n.network_address), 401) for n in nets] + [
            ('192.0.2.1', 200), ('2001:db8::1', 200)]:
        for attempt in range(40):
            result = subprocess.run(['curl', '-s', '--max-time', '2', '--compressed',
                                     '-w', '%{http_code}', '-H', 'X-Real-IP: ' + ip,
                                     'http://127.0.0.1:8923/check'], capture_output=True)
            if result.returncode == 0:
                break
            time.sleep(.25)
        code = int(result.stdout[-3:] or 0)
        if expected == 401 and b'id="anubis_challenge"' not in result.stdout:
            raise RuntimeError("Missing Anubis challenge page")
        if code != expected and not (expected == 200 and 200 <= code < 300):
            raise RuntimeError(f'Anubis expected {expected}, got {code}')


def main():
    ROOT.mkdir(mode=0o755, exist_ok=True)
    lists = []
    for version in (4, 6):
        url = f'https://www.spamhaus.org/drop/drop_v{version}.json'
        with urllib.request.urlopen(url, timeout=20) as response:
            lists.append(parse(response.read(4000000), version))
    print('DROP / DROPv6 counts:', *map(len, lists))
    policy, config = render(lists[0] + lists[1])
    old = {p: p.read_text() if p.exists() else None for p in (POLICY, FILTER)}
    if old[POLICY] == policy and old[FILTER] == config:
        check([group[0] for group in lists])
        return
    try:
        write(POLICY, policy)
        subprocess.run(['systemctl', 'restart', 'cloudwiki-anubis'], check=True)
        check([group[0] for group in lists])
        write(FILTER, config)
        if old[FILTER] is not None:
            subprocess.run(['systemctl', 'reload', 'cloudwiki-caddy'], check=True)
    except BaseException:
        for p, text in old.items():
            if text is None:
                p.unlink(missing_ok=True)
            else:
                write(p, text)
        if old[POLICY]:
            subprocess.run(['systemctl', 'restart', 'cloudwiki-anubis'], check=True)
        raise


if __name__ == '__main__':
    main()
