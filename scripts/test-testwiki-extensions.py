#!/usr/bin/env python3
"""Smoke-test the ManageWiki extension catalog on a disposable development Test Wiki."""
import argparse
import os
from pathlib import Path
import subprocess
import uuid

ROOT = Path(__file__).resolve().parent.parent


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--env-file', default='.env')
    parser.add_argument('--extension', action='append', default=[], metavar='KEY',
                        help='ManageWiki key to test. Repeat to select multiple cases.')
    parser.add_argument('--search', action='store_true', help='Include the optional CirrusSearch profile')
    args = parser.parse_args()

    env = os.environ.copy()
    env.update({
        'COMPOSE_PROJECT_NAME': 'cloudwiki-extension-test-' + uuid.uuid4().hex[:12],
        'MW_ENV': 'development',
        'MW_DOMAIN': 'localhost',
        'MW_BETA_DOMAIN': 'beta.localhost',
        'MW_REALM': 'default',
        'MW_NUMERIC_WIKI_IDS': '0',
        'MW_FARM_READ_ONLY': '0',
        'MW_S3_ENABLED': '0',
        'MW_SEARCH': '0',
        'MW_REMOTE_REPOSITORIES': '0',
        'MW_ANALYTICS': '0',
        'MW_NOTIFICATIONS': '0',
        'MW_CACHE_PURGE': '0',
    })
    compose = ['docker', 'compose', '--env-file', args.env_file, '-f', 'compose.yaml',
               '-f', 'docker/tests/upgrade-source.compose.yaml']
    if args.search:
        compose += ['--profile', 'search']

    def run(command, **kwargs):
        return subprocess.run(compose + command, cwd=ROOT, env=env, **kwargs)

    services = ['database', 'redis', 'memcached']
    if args.search:
        services.append('search')
    fixture = 'testwiki-extensions.php'
    try:
        run(['up', '-d', '--wait', *services], check=True)
        run(['run', '--rm', '--no-deps', 'init', 'php', '/opt/farm/manage.php', 'fresh'], check=True)
        result = run([
            'run', '--rm', '-T', '--no-deps', '--user', 'www-data',
            '-e', 'MW_TESTWIKI_EXTENSION_SUITE=1',
            '-e', f'MW_SEARCH={int(args.search)}',
            '-v', f'{ROOT / "docker/tests" / fixture}:/opt/{fixture}:ro',
            'init', 'php', 'maintenance/run.php', f'/opt/{fixture}', '--wiki=testwiki',
            *['--extension=' + key for key in args.extension],
        ])
        return result.returncode
    finally:
        run(['down', '-v', '--remove-orphans'], check=True)


if __name__ == '__main__':
    raise SystemExit(main())
