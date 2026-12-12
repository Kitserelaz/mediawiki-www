#!/usr/bin/env python3
"""Renew native wildcard TLS and refresh Caddy and HAProxy certificates."""
import argparse
from contextlib import suppress
import grp
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import re
import stat
import tempfile


CERTBOT_CONFIG = Path('/etc/letsencrypt')
HAPROXY_CONFIG = Path('/etc/haproxy/haproxy.cfg')
STAGING_SERVER = 'https://acme-staging-v02.api.letsencrypt.org/directory'


def replace_pem(path, content, mode, uid, gid):
    fd, name = tempfile.mkstemp(dir=path.parent, prefix='.' + path.name)
    temporary = Path(name)
    try:
        with os.fdopen(fd, 'wb') as file:
            file.write(content)
            os.fchown(file.fileno(), uid, gid)
            os.fchmod(file.fileno(), mode)
        temporary.replace(path)
    finally:
        temporary.unlink(missing_ok=True)


def activate(c, live, wildcard_tls, native_tls, haproxy_certs, baseline, approved):
    chain = (live / 'fullchain.pem').read_bytes()
    key = (live / 'privkey.pem').read_bytes()
    combined = chain + key
    caddy_gid = grp.getgrnam('caddy').gr_gid
    updates = {
        native_tls / 'fullchain.pem': (chain, 0o640, 0, caddy_gid),
        native_tls / 'privkey.pem': (key, 0o640, 0, caddy_gid),
    }
    if haproxy_certs is not None:
        updates.update({
            haproxy_certs / 'admin.pem': (combined, 0o600, 0, 0),
            haproxy_certs / 'grafana.pem': (combined, 0o600, 0, 0),
            wildcard_tls / 'fullchain.pem': (chain, 0o600, 0, 0),
            wildcard_tls / 'privkey.pem': (key, 0o600, 0, 0),
        })
    previous = {}
    for path in updates:
        try:
            info = path.stat()
        except FileNotFoundError:
            previous[path] = None
        else:
            previous[path] = (path.read_bytes(), stat.S_IMODE(info.st_mode), info.st_uid, info.st_gid)

    changed = {path: pem for path, pem in updates.items() if pem != previous[path]}
    if not changed:
        return

    # Re-provision the running config so a renewal cannot publish pending Caddyfile edits.
    caddy = ['curl', '--fail', '--silent', '--show-error', '--max-time', '30',
             '--unix-socket', c.CADDY_ADMIN]
    running = c.run([*caddy, 'http://localhost/config/'])
    reload_caddy = [*caddy, '--header', 'Content-Type: application/json',
                    '--header', 'Cache-Control: must-revalidate', '--data-binary', '@-',
                    'http://localhost/load']
    reload_haproxy = ['systemctl', 'reload', 'haproxy']
    replaced = []
    caddy_attempted = haproxy_attempted = False
    try:
        for path, pem in changed.items():
            replace_pem(path, *pem)
            replaced.append(path)
            if path.parent == native_tls:
                approved['files'][str(path)] = hashlib.sha256(pem[0]).hexdigest()
        if haproxy_certs is not None:
            c.run(['haproxy', '-c', '-f', HAPROXY_CONFIG])
        caddy_attempted = True
        c.run(reload_caddy, data=running)
        if haproxy_certs is not None:
            haproxy_attempted = True
            c.run(reload_haproxy)
        c.write_json(baseline, approved)
    except Exception:
        for path in reversed(replaced):
            original = previous[path]
            if original is None:
                path.unlink()
            else:
                replace_pem(path, *original)
        if caddy_attempted:
            with suppress(RuntimeError):
                c.run(reload_caddy, data=running)
        if haproxy_attempted:
            with suppress(RuntimeError):
                c.run(reload_haproxy)
        raise


def renew(c, dry_run=False, edge_domain=None):
    with c.lock():
        base = c.STATE / 'wildcard'
        baseline = c.STATE / c.CONFIG_BASELINE
        approved = json.loads(baseline.read_text())
        # The Docker-issued lineage stores absolute /etc/letsencrypt paths.
        if not CERTBOT_CONFIG.is_dir() or not CERTBOT_CONFIG.samefile(base / 'acme'):
            raise RuntimeError('Run renewal in the native service with its /etc/letsencrypt bind mount')
        native_tls = c.CONFIG / 'tls'
        wildcard_tls = haproxy_certs = None
        credentials = base / 'credentials'
        if edge_domain is None:
            domain = c.environment()['MW_DOMAIN']
            wildcard_tls = base / 'tls'
            haproxy_certs = HAPROXY_CONFIG.parent / 'certs'
            directories = (native_tls, wildcard_tls, haproxy_certs)
            credential = credentials / 'cloudflare.ini'
            guarded = [HAPROXY_CONFIG]
        else:
            if not re.fullmatch(r'[a-z0-9][a-z0-9-]*(?:\.[a-z0-9][a-z0-9-]*)+', edge_domain):
                raise ValueError('Invalid edge domain')
            domain = edge_domain
            native_tls /= domain
            directories = (native_tls,)
            credential = credentials / f'{domain}.ini'
            guarded = []
        guarded.extend(native_tls / name for name in ('fullchain.pem', 'privkey.pem'))
        current = c.capture_config()
        if any(current.get(str(path)) != approved['files'].get(str(path)) for path in guarded):
            raise RuntimeError('Resolve proxy or certificate configuration drift before renewing TLS')
        for directory in directories:
            if not directory.is_dir() or not os.access(directory, os.W_OK | os.X_OK):
                raise RuntimeError(f'Renewal service cannot write to {directory}')

        command = [
            'certbot', 'renew', '--non-interactive', '--cert-name', domain,
            '--no-random-sleep-on-renew',
            '--config-dir', CERTBOT_CONFIG, '--work-dir', base / 'work', '--logs-dir', base / 'logs',
            '--dns-cloudflare', '--dns-cloudflare-credentials', credential,
            # The native helper owns activation. Override saved hooks and ignore hook directories.
            '--no-directory-hooks', '--pre-hook', '/bin/true', '--post-hook', '/bin/true',
            '--deploy-hook', '/bin/true',
        ]
        if dry_run:
            command.extend(['--dry-run', '--server', STAGING_SERVER])
        c.run(command, capture=False)
        if not dry_run:
            activate(c, CERTBOT_CONFIG / 'live' / domain, wildcard_tls, native_tls,
                     haproxy_certs, baseline, approved)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--dry-run', action='store_true',
                        help='Test ACME against Let’s Encrypt staging and skip certificate activation')
    parser.add_argument('--edge-domain',
                        help='Renew an additional domain served directly by Caddy')
    args = parser.parse_args()
    spec = importlib.util.spec_from_file_location('native', '/usr/local/libexec/cloudwiki-native.py')
    controller = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(controller)
    renew(controller, args.dry_run, args.edge_domain)


if __name__ == '__main__':
    main()
