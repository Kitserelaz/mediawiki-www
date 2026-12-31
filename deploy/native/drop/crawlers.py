"""Generate hourly and RecentChanges Anubis exemptions from validated ranges and crawler identities."""
import concurrent.futures
import http.client
import ipaddress
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
import urllib.request

ROOT = Path('/var/lib/cloudwiki-drop')
FEEDS = {
    'Googlebot': 'https://developers.google.com/static/crawling/ipranges/common-crawlers.json',
    'bingbot': 'https://www.bing.com/toolbox/bingbot.json',
    'DuckDuckBot': 'https://duckduckgo.com/duckduckbot.json',
    'Applebot': 'https://search.developer.apple.com/applebot.json',
    'Discordbot': 'https://cdn.discordapp.com/ipranges/discord.json',
    'OAI-SearchBot': 'https://openai.com/searchbot.json',
    'Claude-SearchBot': 'https://claude.com/crawling/bots.json',
    'PerplexityBot': 'https://www.perplexity.ai/perplexitybot.json',
    'meta-webindexer': 'https://stat.ripe.net/data/announced-prefixes/data.json?resource=AS32934',
}
# Pinned to Anubis v1.29.0 data/crawlers/{internet-archive,wikimedia-citoid}.yaml.
# Also require an archival user agent instead of trusting every AS7941 request.
FIXED = {
    'archive.org_bot': ['207.241.224.0/20', '208.70.24.0/21', '2620:0:9c0::/48'],
    'Citoid/WMF': ['208.80.152.0/22', '2620:0:860::/46'],
}
# Preserve Meta's hourly exemption without allowing unchallenged filter crawls.
RECENT_EXCLUDED = {'meta-webindexer'}
AGENTS = {
    'archive.org_bot': r'archive\.org_bot|ia_archiver|InternetArchiveBot|WaybackMachine|archive\.org_bot_wayback',
    'Citoid/WMF': 'Citoid/WMF|ZoteroTranslationServer/WMF',
    'Googlebot': 'Googlebot|Googlebot-Image|Googlebot-News|Googlebot-Video',
}


def parse(name, doc):
    if name == 'meta-webindexer':
        data = doc['data']
        if str(data['resource']) != '32934':
            raise ValueError('Wrong network')
        values = [p['prefix'] for p in data['prefixes']
                  if any(t['endtime'] == data['latest_time'] for t in p['timelines'])]
    else:
        values = [p.get('ipv4Prefix') or p['ipv6Prefix'] for p in doc['prefixes']]
    if not 1 <= len(values) <= 5000:
        raise ValueError('Unexpected feed size')
    nets = [ipaddress.ip_network(v) for v in values]
    if any(not n.is_global or n.is_multicast or n.prefixlen < (12 if n.version == 4 else 24)
           for n in nets):
        raise ValueError('Invalid crawler network')
    return sorted(set(map(str, nets)))


def fetch(name):
    url = FEEDS[name]
    req = urllib.request.Request(url, headers={'User-Agent': 'CloudWiki crawler list updater'})
    with urllib.request.urlopen(req, timeout=12) as response:
        if response.url != url:
            raise ValueError('Unexpected feed redirect')
        return parse(name, json.loads(response.read(2000000)))


def render(networks, base):
    recent = base.startswith('bots:\n  - name: anonymous-recent-changes')
    rules = []
    for name, ranges in networks.items():
        if not ranges:
            raise ValueError('Refusing user-agent-only exemption')
        if recent and name in RECENT_EXCLUDED:
            continue
        pattern = r'(?i)(^|[ (;])(' + AGENTS.get(name, name) + r')($|[/ ;)])'
        rules.append({'name': name.lower().replace('/', '-').replace('.', '-'),
                      'remote_addresses': ranges, 'user_agent_regex': pattern, 'action': 'ALLOW'})
    header = 'bots:\n'
    if not recent and not base.startswith(header + '  - name: hourly-limit'):
        raise ValueError('Unknown base policy format')
    return header + ''.join('  - ' + json.dumps(rule) + '\n' for rule in rules) + base[len(header):]


def probe(port, networks, challenge_status):
    def status(ip, ua):
        conn = http.client.HTTPConnection('127.0.0.1', port, timeout=3)
        try:
            conn.request('GET', '/check', headers={'X-Real-IP': ip, 'User-Agent': ua,
                                                  'Accept-Encoding': 'gzip'})
            response = conn.getresponse()
            response.read()
            return response.status
        finally:
            conn.close()

    for _ in range(40):
        try:
            status('192.0.2.1', 'Browser')
            break
        except ConnectionRefusedError:
            time.sleep(.2)
    for name, ranges in networks.items():
        ip = str(ipaddress.ip_network(ranges[0]).network_address)
        agent = 'Mozilla/5.0 (compatible; ' + name + '/1.0; +https://example.org)'
        expected = challenge_status if port == 8928 and name in RECENT_EXCLUDED else 200
        if status(ip, agent) != expected or status('192.0.2.1', agent) != challenge_status:
            raise RuntimeError('Crawler verification failed for ' + name)
        excluded = {'OAI-SearchBot': 'GPTBot', 'Claude-SearchBot': 'ClaudeBot',
                    'meta-webindexer': 'meta-externalagent'}.get(name, 'Browser')
        if status(ip, excluded + '/1.0') != challenge_status:
            raise RuntimeError('Wrong agent allowed for ' + name)


def update(root=ROOT):
    with concurrent.futures.ThreadPoolExecutor(4) as pool:
        networks = dict(zip(FEEDS, pool.map(fetch, FEEDS)))
    networks.update(FIXED)
    print('Crawler ranges:', {k: len(v) for k, v in networks.items()})
    policies = [
        ('rate', 'cloudwiki-rate-anubis', 8926, 429),
        ('recent-changes', 'cloudwiki-rate-recent-changes', 8928, 418),
    ]
    changes = []
    for stem, service, port, status in policies:
        candidate = render(networks, (root / f'{stem}-base.yaml').read_text())
        path = root / f'{stem}.yaml'
        old = path.read_text()
        if old != candidate:
            changes.append((path, service, port, status, candidate, old))

    def publish(path, text):
        with tempfile.NamedTemporaryFile('w', dir=root, delete=False) as f:
            f.write(text)
            os.fchmod(f.fileno(), 0o644)
        os.replace(f.name, path)

    applied = []
    try:
        for path, service, port, status, candidate, old in changes:
            publish(path, candidate)
            applied.append((path, service, old))
            subprocess.run(['systemctl', 'restart', service], check=True)
            probe(port, networks, status)
            print('Verified crawler exemptions and negative controls for', service)
    except BaseException:
        for path, service, old in applied:
            publish(path, old)
        if applied:
            subprocess.run(['systemctl', 'restart', *(service for _, service, _ in applied)], check=True)
        raise
    if not changes:
        print('Crawler policies unchanged')


if __name__ == '__main__':
    update()
