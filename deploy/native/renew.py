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
        haproxy_certs / 'admin.pem': (combined, 0o600, 0, 0),
        haproxy_certs / 'grafana.pem': (combined, 0o600, 0, 0),
        wildcard_tls / 'fullchain.pem': (chain, 0o600, 0, 0),
        wildcard_tls / 'privkey.pem': (key, 0o600, 0, 0),
        native_tls / 'fullchain.pem': (chain, 0o640, 0, caddy_gid),
        native_tls / 'privkey.pem': (key, 0o640, 0, caddy_gid),
    }
    previous = {}
    for path in updates:
        try:
            info = path.stat()
        except FileNotFoundError:
            previous[path] = None
        else:
            previous[path] = (path.read_bytes(), stat.S_IMODE(info.st_mode), info.st_uid, info.st_gid)

    replaced = []
    reload_command = ['systemctl', 'reload', 'cloudwiki-caddy', 'haproxy']
    reload_attempted = False
    try:
        for path, pem in updates.items():
            if pem != previous[path]:
                replace_pem(path, *pem)
                replaced.append(path)
            if path.parent == native_tls:
                approved['files'][str(path)] = hashlib.sha256(pem[0]).hexdigest()
        c.run(['haproxy', '-c', '-f', HAPROXY_CONFIG])
        reload_attempted = True
        c.run(reload_command)
        c.write_json(baseline, approved)
    except Exception:
        for path in reversed(replaced):
            original = previous[path]
            if original is None:
                path.unlink()
            else:
                replace_pem(path, *original)
        if reload_attempted:
            with suppress(RuntimeError):
                c.run(reload_command)
        raise


def renew(c, dry_run=False):
    with c.lock():
        base = c.STATE / 'wildcard'
        baseline = c.STATE / c.CONFIG_BASELINE
        approved = json.loads(baseline.read_text())
        if c.capture_config() != approved['files']:
            raise RuntimeError('Resolve existing configuration drift before renewing TLS')

        # The Docker-issued lineage stores absolute /etc/letsencrypt paths.
        if not CERTBOT_CONFIG.is_dir() or not CERTBOT_CONFIG.samefile(base / 'acme'):
            raise RuntimeError('Run renewal in the native service with its /etc/letsencrypt bind mount')
        native_tls = c.CONFIG / 'tls'
        wildcard_tls = base / 'tls'
        haproxy_certs = HAPROXY_CONFIG.parent / 'certs'
        for directory in (native_tls, wildcard_tls, haproxy_certs):
            if not directory.is_dir() or not os.access(directory, os.W_OK | os.X_OK):
                raise RuntimeError(f'Renewal service cannot write to {directory}')

        domain = c.environment()['MW_DOMAIN']
        command = [
            'certbot', 'renew', '--non-interactive', '--cert-name', domain,
            '--config-dir', CERTBOT_CONFIG, '--work-dir', base / 'work', '--logs-dir', base / 'logs',
            '--dns-cloudflare', '--dns-cloudflare-credentials', base / 'credentials/cloudflare.ini',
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
    args = parser.parse_args()
    spec = importlib.util.spec_from_file_location('native', '/usr/local/libexec/cloudwiki-native.py')
    controller = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(controller)
    renew(controller, args.dry_run)


if __name__ == '__main__':
    main()
