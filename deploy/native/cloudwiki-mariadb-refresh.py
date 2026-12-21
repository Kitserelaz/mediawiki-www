#!/usr/bin/python3
"""Apply a new 12.3 server binary to active farm instances after apt-daily-upgrade."""
from pathlib import Path
import runpy
import subprocess
import time

SERVER = Path('/usr/sbin/mariadbd')
PROFILE = Path('/etc/apparmor.d/mariadbd')
FARMS = ('wiki-beta', 'cloudwiki')


def active(unit):
    return subprocess.run(['systemctl', 'is-active', '--quiet', unit]).returncode == 0


def stale(farm):
    unit = farm + '-mariadb.service'
    if not active(unit):
        return False
    pid = subprocess.check_output(['systemctl', 'show', unit, '-p', 'MainPID', '--value'],
                                  text=True).strip()
    return not SERVER.samefile(f'/proc/{int(pid)}/exe')


def ready(farm):
    query = ['mariadb', '--no-defaults', f'--socket=/run/{farm}-db/mysql.sock',
             '--connect-timeout=3', '-NBe', 'SELECT VERSION()']
    for _ in range(60):
        result = subprocess.run(query, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
        if result.returncode == 0 and result.stdout.startswith(b'12.3.'):
            return
        time.sleep(1)
    raise RuntimeError(f'{farm} database not ready on 12.3; check the service before reopening')


def refresh(farm, maintenance):
    production = farm == 'cloudwiki'
    roles = ['worker', 'provisioner', 'jobchron', 'scheduler', 'creation-events', 'php']
    if production:
        roles.append('mysql-public')
    writers = [f'{farm}-{role}.service' for role in roles if active(f'{farm}-{role}.service')]
    if production:
        maintenance(True)
    if writers:
        subprocess.run(['systemctl', 'stop', *writers], check=True)
    subprocess.run(['systemctl', 'restart', farm + '-mariadb.service'], check=True)
    ready(farm)
    if writers:
        subprocess.run(['systemctl', 'start', *writers], check=True)
    if production:
        maintenance(False)


def main():
    if not any(stale(farm) for farm in FARMS):
        return
    if b'12.3.' not in subprocess.check_output([SERVER, '--no-defaults', '--version']):
        raise RuntimeError('Unexpected MariaDB branch')
    controller = runpy.run_path('/usr/local/libexec/cloudwiki-native.py')
    with controller['lock']():
        if (controller['STATE']/'native-maintenance.caddy').read_text().strip() != '# online':
            raise RuntimeError('Maintenance already active; defer database refresh')
        subprocess.run(['apparmor_parser', '-r', PROFILE], check=True)
        for farm in FARMS:
            if stale(farm):
                refresh(farm, controller['maintenance'])


if __name__ == '__main__':
    main()
