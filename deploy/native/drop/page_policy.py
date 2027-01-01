"""Classify wiki page reads after the renderer has declined them."""
import ipaddress
import json
import re
import unicodedata
from pathlib import Path
from urllib.parse import parse_qsl, unquote

PAGES = Path('/var/lib/cloudwiki-page-policy/pages.json')
CRAWLERS = Path('/var/lib/cloudwiki-drop/recent-changes.yaml')
NAMES = {'special': -1, 'user': 2, 'user_talk': 3, 'mediawiki': 8}
SPECIAL = {'login': 'login', 'userlogin': 'login', 'createaccount': 'signup',
           'recentchanges': 'recent', 'recentchangeslinked': 'recent', 'relatedchanges': 'recent',
           'centrallogin': 'callback', 'centralautologin': 'callback', 'discordcallback': 'callback',
           'oauth': 'callback', 'oauthauthorize': 'callback'}


def normalize(text):
    return re.sub(r'[ _]+', '_', unicodedata.normalize('NFC', text).casefold()).strip('_')


def aliases(names, special):
    ns = {normalize(k): v for k, v in dict(names).items()}
    pages = {}
    for name, variants in dict(special).items():
        kind = SPECIAL.get(name.casefold())
        if kind:
            pages.update((normalize(alias), kind) for alias in variants)
    return ns, pages


class PagePolicy:
    def __init__(self, pages=None, crawlers=None):
        self.pages, self.crawlers = pages or PAGES, crawlers or CRAWLERS
        self.sites, self.bots, self.stamps = {}, [], {}

    def refresh(self):
        for path in (self.pages, self.crawlers):
            if not path.is_file():
                continue
            stamp = path.stat().st_mtime_ns
            if self.stamps.get(path) == stamp:
                continue
            if path == self.pages:
                data = json.loads(path.read_text())
                langs = {code: aliases(*items) for code, items in data['languages'].items()}
                sites = {}
                for host, code, local in data['sites']:
                    ns, pages = langs[code]
                    sites[host] = (NAMES | ns | aliases(local, {})[0], SPECIAL | pages)
                self.sites = sites
            else:
                # Reuse the generated RecentChanges exemptions, including both
                # the approved user-agent pattern and verified address ranges.
                bots = []
                for line in path.read_text().splitlines():
                    if line.startswith('  - {'):
                        item = json.loads(line[4:])
                        if item['action'] == 'ALLOW':
                            bots.append((re.compile(item['user_agent_regex']),
                                         tuple(map(ipaddress.ip_network, item['remote_addresses']))))
                self.bots = bots
            self.stamps[path] = stamp

    def classify(self, host, uri, method, ip, agent):
        path, _, query = uri.partition('?')
        path = unquote(path)
        args = dict(parse_qsl(query, keep_blank_values=True))
        script = re.fullmatch(r'/(?:w/)?index[.]php(?:/(.*))?', path)
        if script or path == '/':
            title = args.get('title', (script and script[1]) or '')
        elif path.startswith(('/w/', '/wiki/')):
            title = path.split('/', 2)[2]
        else:
            return ''
        ns, pages = self.sites.get(host, (NAMES, SPECIAL))
        prefix, colon, rest = title.strip(' _').lstrip(':').partition(':')
        number = ns.get(normalize(prefix)) if colon else None
        if number == -1:
            kind = pages.get(normalize(rest.split('/', 1)[0]), 'cookie')
            if kind == 'login' or kind == 'callback':
                return kind
            if kind in ('recent', 'signup'):
                return kind if method != 'POST' else ''
        if method == 'POST':
            return ''
        if (number in (-1, 2, 3, 8)
                or args.get('action') in ('history', 'edit', 'submit')
                or args.get('veaction') in ('edit', 'editsource')
                or args.get('useformat') in ('mobile', 'desktop')
                or any(k in args for k in ('diff', 'oldid', 'mobileaction'))):
            if any(pattern.search(agent) and any(ip in net for net in nets)
                   for pattern, nets in self.bots):
                return ''
            return 'cookie'
        return ''
