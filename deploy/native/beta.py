#!/usr/bin/env python3
"""Set up a separate native beta farm on the CloudWiki production host."""

import argparse
import grp
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import pwd
import secrets
import shutil
import subprocess
import tempfile
import time

SOURCE = Path('/var/www-beta')
WIKI = SOURCE / 'mediawiki'
HELPERS = SOURCE / 'docker/mediawiki'
CONFIG = Path('/etc/cloudwiki-beta')
DATA = Path('/var/lib/cloudwiki-beta')
DOMAIN = 'beta.cloudwiki.us'
APP = 'wiki-beta'
DB = 'wiki-beta-db'
WEB = 'wiki-beta-web'
SOCKET = '/run/wiki-beta-db/mysql.sock'
UNITS = Path('/etc/systemd/system')


def run(*args, **kwargs):
    return subprocess.run(args, check=True, **kwargs)


def write(path, value, mode=0o644, group='root'):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as output:
        temporary = Path(output.name)
        try:
            output.write(value.encode() if isinstance(value, str) else value)
            output.flush()
            os.fchmod(output.fileno(), mode)
            os.fchown(output.fileno(), 0, grp.getgrnam(group).gr_gid)
            temporary.replace(path)
        finally:
            temporary.unlink(missing_ok=True)


def directory(path, user='root', group='root', mode=0o750):
    path.mkdir(exist_ok=True, parents=True)
    shutil.chown(path, user, group)
    path.chmod(mode)


def user(name):
    try:
        pwd.getpwnam(name)
    except KeyError:
        run('useradd', '--system', '--user-group', '--no-create-home', '--shell', '/usr/sbin/nologin', name)


def link(path, target):
    if not path.is_symlink() and not path.exists():
        path.symlink_to(target, target_is_directory=True)
    if not path.is_symlink() or path.resolve() != target.resolve():
        raise RuntimeError(f'Unexpected existing path: {path}')


def service(name, account, command, memory, extra='', farm=False):
    env = f'EnvironmentFile={CONFIG}/farm.env\nWorkingDirectory={WIKI}\n' if farm else ''
    write(UNITS / f'wiki-beta-{name}.service', f'''[Unit]
Description=CloudWiki beta {name}
After=network-online.target
Wants=network-online.target

[Service]
User={account}
Group={account}
{env}ExecStart={command}
Restart=on-failure
RestartSec=5
MemoryMax={memory}
UMask=0027
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
{extra}
[Install]
WantedBy=multi-user.target
''')


def native():
    spec = importlib.util.spec_from_file_location('stable_control', '/usr/local/libexec/cloudwiki-native.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def guarded_change(path, content, validate, activate):
    stable = native()
    with stable.lock():
        previous = path.read_bytes()
        baseline_file = stable.STATE / stable.CONFIG_BASELINE
        baseline = json.loads(baseline_file.read_text())
        previous_hash = hashlib.sha256(previous).hexdigest()
        accepted = baseline['files'].get(str(path)) == previous_hash
        if not accepted and previous != content.encode():
            raise RuntimeError(f'Reconcile existing drift in {path} before changing it')
        if previous == content.encode():
            return
        try:
            write(path, content)
            validate()
            activate()
            baseline['files'][str(path)] = hashlib.sha256(path.read_bytes()).hexdigest()
            stable.save_config_baseline(stable.STATE, baseline['files'], 'Approved beta farm integration')
        except Exception:
            write(path, previous)
            activate()
            raise


def database_profile():
    path = Path('/etc/apparmor.d/local/mariadbd')
    profile = Path('/etc/apparmor.d/mariadbd')
    rules = f'''\n# CloudWiki beta database
{CONFIG}/mysql.cnf r,
{DATA}/mysql/ r,
{DATA}/mysql/** rwk,
/run/wiki-beta-db/ r,
/run/wiki-beta-db/** rwk,
'''
    content = path.read_text()
    if rules not in content:
        guarded_change(path, content + rules, lambda: run('apparmor_parser', '-Q', '-r', str(profile)),
                       lambda: run('apparmor_parser', '-r', str(profile)))


def certificate():
    live = DATA / 'acme/live' / DOMAIN
    cert = live / 'cert.pem'
    result = run('openssl', 'x509', '-in', str(cert), '-noout', '-ext', 'subjectAltName',
                 capture_output=True, text=True)
    if f'DNS:*.{DOMAIN}' not in result.stdout.split():
        raise RuntimeError('Beta wildcard certificate is required')
    run('openssl', 'x509', '-in', str(cert), '-noout', '-checkend', '86400', stdout=subprocess.DEVNULL)
    tls = CONFIG / 'tls'
    directory(tls, group=WEB)
    write(tls / 'fullchain.pem', (live / 'fullchain.pem').read_bytes(), 0o640, WEB)
    write(tls / 'privkey.pem', (live / 'privkey.pem').read_bytes(), 0o640, WEB)
    if subprocess.run(['systemctl', 'is-active', '--quiet', 'wiki-beta-caddy']).returncode == 0:
        run('systemctl', 'reload', 'wiki-beta-caddy')


def configure():
    for name in (APP, DB, WEB):
        user(name)
    directory(CONFIG, mode=0o755)
    directory(DATA, mode=0o755)
    for name in ('cache', 'farm-cache', 'uploads', 'dumps', 'runtime', 'redis'):
        directory(DATA / name, APP, APP)
    directory(DATA / 'mysql', DB, DB)
    directory(DATA / 'caddy', WEB, WEB)
    secret_dir = CONFIG / 'secrets'
    directory(secret_dir, group=APP)
    farm = secret_dir / 'farm.json'
    if not farm.exists():
        write(farm, json.dumps({name: secrets.token_hex(32)
                                for name in ('db_password', 'secret_key', 'upgrade_key')}), 0o640, APP)
    admin = secret_dir / 'admin-password'
    if not admin.exists():
        write(admin, secrets.token_urlsafe(28) + '\n', 0o640, APP)
    private_key = secret_dir / 'oauth-private.key'
    if not private_key.exists():
        key = run('openssl', 'genpkey', '-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:2048',
                  capture_output=True).stdout
        write(private_key, key, 0o640, APP)
    public_key = run('openssl', 'pkey', '-in', str(private_key), '-pubout', capture_output=True).stdout
    write(secret_dir / 'oauth-public.key', public_key, 0o640, APP)
    for name, target in {'cache': DATA / 'cache', 'cw_cache': DATA / 'farm-cache',
                         'images': DATA / 'uploads'}.items():
        link(WIKI / name, target)
    (WIKI / 'docker').mkdir(exist_ok=True)
    link(WIKI / 'docker/mediawiki', HELPERS)
    write(WIKI / 'PrivateSettings.php', "<?php require __DIR__ . '/docker/mediawiki/private.php';\n")
    write(CONFIG / 'LocalSettings.php', '''<?php
require '/var/www-beta/mediawiki/LocalSettings.php';
$wgShowExceptionDetails = false;
$wgUseInstantCommons = false;
$wgUseQuickInstantCommons = false;
$wgForeignFileRepos = [];
$wgPingback = false;
''')
    env = dict(
        MW_FARM_RUNTIME='native-beta', MW_ENV='production', MW_DOMAIN=DOMAIN, MW_REALM='default',
        MW_INSTALL_PATH=WIKI, MW_FARM_HELPERS=HELPERS, MW_CONFIG_FILE=CONFIG / 'LocalSettings.php',
        MW_DB_HOST='127.0.0.1', MW_DB_PORT=3507, MW_DB_USER='mediawiki',
        MW_REDIS='127.0.0.1:17379', MW_MEMCACHED='127.0.0.1:12211',
        MW_SECRETS_DIRECTORY=secret_dir, MW_SECRETS_FILE=farm,
        MW_PHP_CLI='/usr/bin/php8.5', MW_UPLOAD_ROOT=DATA / 'uploads',
        MW_DUMP_DIRECTORY=DATA / 'dumps', MW_HEARTBEAT_DIRECTORY=DATA / 'runtime',
        MW_FPM_SOCKET='/run/wiki-beta-php/wiki.sock', MW_LEGACY_BRANDING=0,
        MW_S3_ENABLED=0, MW_EMAIL_ENABLED=0, MW_CACHE_PURGE=0, MW_ANALYTICS=0,
        MW_NOTIFICATIONS=0, MW_CUSTOM_DOMAINS_ROUTING=0, MW_NUMERIC_WIKI_IDS=0,
        MW_CREATION_EVENTS_BIND='127.0.0.1', MW_CREATION_EVENTS_PORT=8191,
        MW_CREATION_PROBE_URL='http://127.0.0.1:8183/wiki-creation/probe',
    )
    write(CONFIG / 'farm.env', ''.join(f'{k}={v}\n' for k, v in env.items()), 0o600)
    write(CONFIG / 'mysql.cnf', f'''[mysqld]
bind-address=127.0.0.1
port=3507
socket={SOCKET}
pid-file=/run/wiki-beta-db/mysql.pid
datadir={DATA}/mysql
innodb_buffer_pool_size=96M
max_connections=20
skip_name_resolve=1
''')
    database_profile()
    if not (DATA / 'mysql/mysql').exists():
        run('runuser', '-u', DB, '--', 'mariadb-install-db', '--no-defaults', f'--datadir={DATA}/mysql',
            '--auth-root-authentication-method=socket', '--auth-root-socket-user=root', '--skip-test-db')
    service('mariadb', DB, f'/usr/sbin/mariadbd --defaults-file={CONFIG}/mysql.cnf', '384M',
            f'RuntimeDirectory=wiki-beta-db\nReadWritePaths={DATA}/mysql /run/wiki-beta-db')
    write(CONFIG / 'redis.conf', f'''bind 127.0.0.1
protected-mode yes
port 17379
dir {DATA}/redis
appendonly yes
maxmemory 64mb
maxmemory-policy noeviction
''')
    service('redis', APP, f'/usr/bin/redis-server {CONFIG}/redis.conf', '128M',
            f'ReadWritePaths={DATA}/redis')
    service('memcached', APP, '/usr/bin/memcached -l 127.0.0.1 -p 12211 -U 0 -m 32', '64M')
    write(CONFIG / 'php-fpm.conf', f'''[global]
error_log=/proc/self/fd/2
[wiki]
user={APP}
group={APP}
listen=/run/wiki-beta-php/wiki.sock
listen.group={WEB}
listen.mode=0660
pm=ondemand
pm.max_children=2
pm.process_idle_timeout=25s
pm.max_requests=300
clear_env=no
catch_workers_output=yes
php_admin_value[memory_limit]=256M
php_admin_value[apc.shm_size]=32M
php_admin_value[upload_max_filesize]=30M
php_admin_value[post_max_size]=32M
php_admin_flag[display_errors]=off
''')
    app_paths = f'ReadWritePaths={DATA}/uploads {DATA}/dumps {DATA}/farm-cache {DATA}/cache {DATA}/runtime'
    service('php', APP, f'/usr/sbin/php-fpm8.5 --nodaemonize --fpm-config {CONFIG}/php-fpm.conf', '560M',
            f'{app_paths}\nRuntimeDirectory=wiki-beta-php\nRuntimeDirectoryMode=0755\nSupplementaryGroups={WEB}', True)
    cron = (SOURCE / 'docker/maintenance.json').read_text().replace('/opt/farm', str(HELPERS)).replace('/var/www/mediawiki', str(WIKI))
    write(CONFIG / 'maintenance.json', cron)
    for name, command in {
        'worker': f'/usr/bin/php8.5 {HELPERS}/worker.php',
        'provisioner': f'/usr/bin/php8.5 {HELPERS}/stream-worker.php provision',
        'jobchron': f'/usr/bin/php8.5 {HELPERS}/jobchron.php',
        'creation-events': f'/usr/bin/python3 {HELPERS}/creation-events.py',
    }.items():
        service(name, APP, command, '220M', app_paths, True)
    service('scheduler', APP, f'/usr/bin/php8.5 {HELPERS}/scheduler.php', '220M',
            f'{app_paths}\nEnvironment=MW_MAINTENANCE_FILE={CONFIG}/maintenance.json', True)

    wiki = (SOURCE / 'docker/caddy/wiki.caddy').read_text()
    start = wiki.index('        @numericFarmHost')
    end = wiki.index('        @creationEvents', start)
    wiki = wiki[:start] + wiki[end:]
    wiki = wiki.replace('/var/www/mediawiki', str(WIKI)).replace('php:9000', 'unix//run/wiki-beta-php/wiki.sock')
    wiki = wiki.replace('creation-events:8080', '127.0.0.1:8191').replace('http://:8083', 'http://:8183')
    write(CONFIG / 'wiki.caddy', wiki)
    write(CONFIG / 'Caddyfile', f'''{{
    admin unix//run/wiki-beta-caddy/admin.sock
    default_bind 127.0.0.1
    https_port 19443
    auto_https disable_redirects
    servers 127.0.0.1:19443 {{
        strict_sni_host on
        listener_wrappers {{
            proxy_protocol {{
                timeout 2s
                allow 127.0.0.1/32
                fallback_policy reject
            }}
            tls
        }}
    }}
}}
import {CONFIG}/wiki.caddy
https://*.{DOMAIN}:19443 {{
    tls {CONFIG}/tls/fullchain.pem {CONFIG}/tls/privkey.pem
    import wiki
}}
''')
    service('caddy', WEB, f'/usr/bin/caddy run --config {CONFIG}/Caddyfile', '128M',
            f'''Environment=MW_DOMAIN={DOMAIN} XDG_DATA_HOME={DATA}/caddy XDG_CONFIG_HOME={DATA}/caddy
RuntimeDirectory=wiki-beta-caddy
RuntimeDirectoryMode=0750
ReadWritePaths={DATA}/caddy /run/wiki-beta-caddy
ExecReload=/usr/bin/caddy reload --address unix//run/wiki-beta-caddy/admin.sock --config {CONFIG}/Caddyfile''')
    write(UNITS / 'wiki-beta-renew.service', f'''[Unit]
Description=Renew the CloudWiki beta wildcard certificate
Wants=network-online.target
After=network-online.target
[Service]
Type=oneshot
UMask=0077
ExecStart=/usr/bin/certbot renew --non-interactive --cert-name {DOMAIN} --config-dir {DATA}/acme --work-dir {DATA}/acme-work --logs-dir {DATA}/acme-logs --deploy-hook "/usr/bin/python3 {SOURCE}/deploy/native/beta.py certificate"
''')
    write(UNITS / 'wiki-beta-renew.timer', '''[Unit]
Description=Check CloudWiki beta wildcard renewal twice daily
[Timer]
OnCalendar=*-*-* 01,13:00:00
RandomizedDelaySec=1h
Persistent=true
[Install]
WantedBy=timers.target
''')
    return {k: str(v) for k, v in env.items()}


def initialize(env):
    for _ in range(45):
        if subprocess.run(['mariadb-admin', f'--socket={SOCKET}', 'ping'], stderr=subprocess.DEVNULL,
                          stdout=subprocess.DEVNULL).returncode == 0:
            break
        time.sleep(1)
    else:
        raise RuntimeError('Beta database did not start')
    if (DATA / 'farm-cache/.fresh-production-complete').is_file():
        return
    root_file = CONFIG / 'secrets/db-root-password'
    password = secrets.token_hex(32)
    ddl = ("CREATE OR REPLACE USER 'root'@'127.0.0.1' IDENTIFIED BY '" + password + "'; "
           "GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;")
    try:
        write(root_file, password, 0o640, APP)
        run('mariadb', f'--socket={SOCKET}', input=ddl, text=True)
        run('runuser', '-u', APP, '--', 'env', *(f'{k}={v}' for k, v in env.items()),
            '/usr/bin/php8.5', str(HELPERS / 'manage.php'), 'fresh-production', cwd=WIKI)
    finally:
        root_file.unlink(missing_ok=True)
        run('mariadb', f'--socket={SOCKET}', input="DROP USER IF EXISTS 'root'@'127.0.0.1';", text=True)


def install():
    env = configure()
    certificate()
    run('runuser', '-u', WEB, '--', 'env', f'MW_DOMAIN={DOMAIN}',
        f'XDG_DATA_HOME={DATA}/caddy', f'XDG_CONFIG_HOME={DATA}/caddy',
        'caddy', 'validate', '--config', str(CONFIG / 'Caddyfile'))
    run('systemctl', 'daemon-reload')
    run('systemctl', 'enable', '--now', 'wiki-beta-mariadb', 'wiki-beta-redis', 'wiki-beta-memcached')
    initialize(env)
    app = ['php', 'caddy', 'worker', 'provisioner', 'jobchron', 'scheduler', 'creation-events']
    run('systemctl', 'enable', '--now', *(f'wiki-beta-{name}' for name in app), 'wiki-beta-renew.timer')


def edge():
    path = Path('/etc/haproxy/haproxy.cfg')
    content = path.read_text()
    if 'backend wiki_beta_tls\n' in content.splitlines(keepends=True):
        return
    old = '    default_backend wiki_tls\n'
    if content.count(old) != 1:
        raise RuntimeError('Unexpected stable HTTPS configuration')
    content = content.replace(old,
        '    use_backend wiki_beta_tls if { req.ssl_sni -m reg -i ^[a-z0-9-]+[.]beta[.]cloudwiki[.]us$ }\n' + old)
    old = '    default_backend wiki_http\n'
    if content.count(old) != 1:
        raise RuntimeError('Unexpected stable HTTP configuration')
    content = content.replace(old,
        '    http-request redirect scheme https code 308 if { hdr(host) -m reg -i ^[a-z0-9-]+[.]beta[.]cloudwiki[.]us(:80)?$ }\n' + old)
    content += '\nbackend wiki_beta_tls\n    server caddy 127.0.0.1:19443 send-proxy-v2\n'
    guarded_change(path, content, lambda: run('haproxy', '-c', '-f', str(path)),
                   lambda: run('systemctl', 'reload', 'haproxy'))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('install', 'certificate', 'edge'))
    if os.geteuid() != 0:
        raise SystemExit('Run as root')
    {'install': install, 'certificate': certificate, 'edge': edge}[parser.parse_args().action]()


if __name__ == '__main__':
    main()
