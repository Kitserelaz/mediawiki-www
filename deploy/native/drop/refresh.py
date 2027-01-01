"""Sync Spamhaus DROP to both filters and optionally supplement Cloudflare."""
import http.client
import re
import urllib.parse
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


EDGE = ROOT / 'edge.json'
TOKEN = Path('/etc/cloudwiki/secrets/cloudwiki-drop-token')
ABUSE_KEY = Path('/etc/cloudwiki/secrets/abuseipdb-key')
MAX_ITEMS = 10000


def abuse_feed():
    conn = http.client.HTTPSConnection('api.abuseipdb.com', timeout=20)
    try:
        conn.request('GET', f'/api/v2/blacklist?confidenceMinimum=100&limit={MAX_ITEMS}',
                     headers={'Key': ABUSE_KEY.read_text().strip(), 'Accept': 'application/json'})
        response = conn.getresponse()
        if response.status != 200:
            raise RuntimeError(f'AbuseIPDB HTTP {response.status}')
        return json.load(response)['data']
    finally:
        conn.close()


def supplement(nets, rows, capacity):
    # Preserve feed order (most recently reported first). Never widen an IP to a subnet.
    desired = set(nets)
    prefixes = {4: set(), 6: set()}
    for net in nets:
        prefixes[net.version].add(net.prefixlen)
    for row in rows:
        if len(desired) >= capacity:
            break
        if row['abuseConfidenceScore'] != 100:
            continue
        ip = ipaddress.ip_address(row['ipAddress'])
        if not ip.is_global or ip.is_multicast or getattr(ip, 'scope_id', None):
            continue
        if any(ipaddress.ip_network((ip, bits), strict=False) in nets
               for bits in prefixes[ip.version]):
            continue
        desired.add(ipaddress.ip_network(ip))
    if len(desired) == len(nets) and capacity > len(nets):
        raise ValueError('No eligible AbuseIPDB addresses')
    return desired


def api(path, payload=None):
    # Never follow redirects or put the token in arguments, logs or URLs.
    conn = http.client.HTTPSConnection('api.cloudflare.com', timeout=12)
    try:
        conn.request('GET' if payload is None else 'PUT', '/client/v4/accounts/' + path,
                     None if payload is None else json.dumps(payload),
                     {'Authorization': 'Bearer ' + TOKEN.read_text().strip(),
                      'Content-Type': 'application/json'})
        response = conn.getresponse()
        data = json.load(response)
        if response.status >= 300 or not data.get('success'):
            codes = [e.get('code') for e in data.get('errors', [])]
            raise RuntimeError(f'Cloudflare HTTP {response.status}, errors {codes}')
        return data
    finally:
        conn.close()


def items(path):
    result = set()
    cursor = ''
    for _ in range(110):
        data = api(path + '?per_page=500' + cursor)
        result.update(ipaddress.ip_network(item['ip']) for item in data['result'])
        after = data.get('result_info', {}).get('cursors', {}).get('after')
        if not after:
            return result
        cursor = '&cursor=' + urllib.parse.quote(after, safe='')
    raise RuntimeError('Unexpected Cloudflare list pagination')


def sync(nets, settings):
    account, list_id = settings['account'], settings['list']
    if not all(re.fullmatch('[0-9a-f]{32}', v) for v in (account, list_id)):
        raise ValueError('Invalid Cloudflare identifier')
    base = account + '/rules/lists/'
    target = base + list_id
    meta = api(target)['result']
    desired = set(nets)
    if meta['name'] != 'spamhaus_drop' or meta['kind'] != 'ip' or not 1 <= len(desired) <= MAX_ITEMS:
        raise ValueError('Unexpected Cloudflare list or size')
    if settings.get('abuseipdb') is True:
        lists = api(base.rstrip('/'))['result']
        if not any(entry['id'] == list_id for entry in lists):
            raise ValueError('Missing DROP list in Cloudflare inventory')
        capacity = MAX_ITEMS - sum(entry['num_items'] for entry in lists if entry['id'] != list_id)
        if capacity < len(desired):
            raise ValueError('Not enough Cloudflare capacity for Spamhaus DROP')
        if capacity > len(desired):
            count = len(desired)
            desired = supplement(desired, abuse_feed(), capacity)
            print('Cloudflare Spamhaus / AbuseIPDB score 100:', count, len(desired) - count)
    path = target + '/items'
    if items(path) != desired:
        payload = [{'ip': str(n.network_address) if n.num_addresses == 1 else str(n)}
                   for n in sorted(desired, key=str)]
        op = api(path, payload)['result']['operation_id']
        for _ in range(30):
            time.sleep(2)
            status = api(base + 'bulk_operations/' + op)['result']['status']
            if status == 'completed':
                break
            if status not in ('pending', 'running'):
                raise RuntimeError('Cloudflare list replacement failed')
        else:
            raise RuntimeError('Cloudflare list operation timed out')
        if items(path) != desired:
            raise RuntimeError('Cloudflare list verification failed')
    print('Verified Cloudflare spamhaus_drop entries:', len(desired))


def edge_peers():
    # Use exactly the published peer networks already trusted on the TLS listener.
    source = Path('/etc/cloudwiki/caddy/Caddyfile').read_text()
    tls = source.split('servers 127.0.0.1:18443 {', 1)[1].split('\n    }', 1)[0]
    line = next(line for line in tls.splitlines() if line.strip().startswith('trusted_proxies static '))
    peers = [ipaddress.ip_network(v) for v in line.split()[2:]]
    if not peers or any(not p.is_global or p.prefixlen < 8 for p in peers):
        raise ValueError('Invalid edge proxy configuration')
    return peers


def validate_ranges(ranges, version):
    if not (100 if version == 4 else 10) <= len(ranges) <= 20000:
        raise ValueError(f'Invalid DROP IPv{version} range count')
    nets = [ipaddress.ip_network(value) for value in ranges]
    if any(n.version != version or n.prefixlen < (8 if version == 4 else 16)
           or not n.is_global for n in nets):
        raise ValueError(f'Unexpected DROP IPv{version} range')
    return nets


def parse(data, version):
    rows = [json.loads(line) for line in data.splitlines() if line.strip()]
    meta = rows.pop()
    age = time.time() - meta['timestamp']
    if (meta['type'] != 'metadata' or meta['records'] != len(rows)
            or not -3600 < age < float('inf')):
        raise ValueError(f'Invalid or incomplete DROP IPv{version} feed')
    nets = validate_ranges([row['cidr'] for row in rows], version)
    if age < 7 * 86400:
        return nets

    # The publication timestamp may remain unchanged between list edits.
    # Never install changes from an old feed, even during initial setup.
    rule = json.loads(POLICY.read_text())['bots'][0]
    if rule['name'] != 'spamhaus-drop' or rule['action'] != 'CHALLENGE':
        raise ValueError('Unexpected installed DROP policy')
    installed = [cidr for cidr in rule['remote_addresses']
                 if ipaddress.ip_network(cidr).version == version]
    previous = validate_ranges(installed, version)
    print(f'WARNING: DROP IPv{version} feed is {age / 86400:.1f} days old, '
          f'retaining {len(previous)} installed ranges (changed={set(previous) != set(nets)})')
    return previous


def render(nets, peers=()):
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
    # A claimed CF header alone must never exempt a direct client. HAProxy
    # passes the real TCP peer to Caddy via PROXY v2 on the TLS listener.
    exempt = """
    not {
        host nozomi.wiki *.nozomi.wiki
        remote_ip %s
        header CF-Connecting-IP *
    }""" % ' '.join(map(str, peers)) if peers else ''
    config = """@dropRange client_ip %s
vars @dropRange cwDrop true
@dropCandidate {
    vars cwDrop true%s
}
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
""" % (' '.join(ranges), exempt, headers, headers)
    if (ROOT / 'rate.caddy').is_file():
        config += """@rateEligible not vars cwDrop true
route @rateEligible {
    import /var/lib/cloudwiki-drop/rate.caddy
}
"""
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
    nets = lists[0] + lists[1]
    peers = []
    if EDGE.exists():
        settings = json.loads(EDGE.read_text())
        if settings['enabled'] is True:
            peers = edge_peers()
        sync(nets, settings)
    policy, config = render(nets, peers)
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
