#!/usr/bin/env python3
"""Retire recorded migration resources and rotate complete native recovery points."""
import argparse
import importlib.util
import json
from pathlib import Path
import re
import shutil
import time


def docker_absent(saved):
    paths = [Path(v) for v in saved.values() if isinstance(v, str) and v.startswith('/')]
    if not paths or any(not str(path).startswith('/var/lib/docker/') for path in paths):
        return False
    paths.extend(map(Path, ['/run/docker.sock', '/var/lib/docker', '/var/lib/containerd',
                            '/var/snap/docker', '/etc/docker']))
    return not any(p.exists() or p.is_symlink() for p in paths)


def retire(c, saved):
    if not shutil.which('docker'):
        if not docker_absent(saved):
            raise RuntimeError('Docker CLI absent but retirement cannot be confirmed')
        print('Docker already removed; no recorded Docker paths remain')
        return
    names=c.run(['docker','ps','-aq']).decode().split()
    existing=json.loads(c.run(['docker','inspect',*names])) if names else []
    selected=[row for row in existing if row['Name'].lstrip('/') in saved['containers']]
    if any(row['State']['Running'] for row in selected):raise RuntimeError('Recorded Docker containers are running; cleanup refused')
    if selected:c.run(['docker','rm',*[row['Id'] for row in selected]])
    other=[m['Source'] for row in existing if row not in selected for m in row['Mounts']]
    volumes=c.run(['docker','volume','ls','--format','{{.Name}}']).decode().split()
    for name in volumes:
        if not name.startswith(('cloudwiki-production_','cloudwiki-chronological-','cloudwiki-monitoring_')):continue
        v=json.loads(c.run(['docker','volume','inspect',name]))[0]
        if v['Mountpoint'] not in [value for value in saved.values() if isinstance(value,str)]:continue
        if any(path==v['Mountpoint'] or path.startswith(v['Mountpoint']+'/') for path in other):continue
        c.run(['docker','volume','rm',name])
    # Never stop a Docker daemon that has unrelated workloads.
    if c.run(['docker','ps','-q']).strip():raise RuntimeError('Unrelated Docker workloads exist; daemon retained')
    c.run(['systemctl','disable','--now','docker.service','docker.socket','containerd.service'])


def expired(c):
    releases = c.BASE / 'releases'
    records = sorted((c.STATE / 'history').glob('native-*.json'),
                     key=lambda p: p.stat().st_mtime, reverse=True)
    active = c.active().resolve()
    existing = []
    for record in records:
        commit = json.loads(record.read_text())['commit']
        if not re.fullmatch('[0-9a-f]{40}', commit):
            continue
        path = releases / commit
        if (path not in existing and not path.is_symlink() and
                (path / 'release.json').is_file()):
            existing.append(path)
    for path in existing[2:]:
        if path.resolve() != active:
            yield path

    complete = []
    for path in (c.DATA / 'backups').glob('native-*'):
        if path.is_symlink() or not re.fullmatch(r'native-[0-9]+-[0-9a-f]{12}', path.name):
            continue
        marker = path / 'manifest.json'
        if marker.is_symlink() or not marker.is_file():
            continue
        manifest = json.loads(marker.read_text())
        hashes = manifest.get('sha256', {})
        if (manifest.get('runtime') == 'native' and isinstance(hashes, dict) and hashes and
                all(Path(k).name == k and (path / k).is_file() and not (path / k).is_symlink()
                    and c.file_hash(path / k) == hashes[k] for k in hashes)):
            complete.append(path)
    complete.sort(key=lambda p: p.stat().st_mtime, reverse=True)
    yield from complete[3:]


def main(c, dry_run):
    with c.lock():
        folder = c.STATE / 'native-migration'
        marker = folder / 'completed.json'
        if not marker.exists():
            raise SystemExit('No completed migration')
        completed = json.loads(marker.read_text())
        c.probe()
        if not completed.get('docker_retired') and time.time() >= completed['retain_docker_until']:
            saved = json.loads((folder / 'inventory.json').read_text())
            if dry_run:
                print('Docker paths absent:', docker_absent(saved))
            else:
                retire(c, saved)
                completed['docker_retired'] = int(time.time())
                c.write_json(marker, completed)
        paths = list(expired(c))
        print('Eligible native artifacts:', len(paths))
        for path in paths:
            print('Would remove' if dry_run else 'Removing', path)
            if not dry_run:
                shutil.rmtree(path)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--dry-run', action='store_true')
    spec = importlib.util.spec_from_file_location('native', '/usr/local/libexec/cloudwiki-native.py')
    controller = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(controller)
    main(controller, parser.parse_args().dry_run)
