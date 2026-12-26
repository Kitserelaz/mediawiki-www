#!/usr/bin/env python3
"""Smoke-test the ManageWiki extension catalog on a disposable development Test Wiki."""
import argparse
import json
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
    parser.add_argument('--repairs', action='store_true',
                        help='Also install catalog tables and test page saves, import summaries, comments, video and speech')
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
            *(['--install-tables'] if args.repairs else []),
            *['--extension=' + key for key in args.extension],
        ])
        if result.returncode or not args.repairs:
            return result.returncode

        # CommentStreams and Moderation are mutually exclusive in ManageWiki.
        # Load each configuration in a separate process, with its own schema hooks.
        for target, extra, check in [
            ('Tilesheets', ['Moderation', 'AutoCreatePage', 'EmbedSpotify', 'LinkCards', 'Preloader',
                            'TreeAndMenu', 'Video', 'Phonos'], 'extension-repairs.php'),
            ('CommentStreams', [], 'extension-repairs.php'),
            ('SimpleBlogPage', ['StandardDialogs', 'DataMaps', 'Data Transfer'], 'extension-repairs.php'),
            ('DataTransfer', ['Highlight Links in Category'], 'legacy-linktarget.php'),
            ('SemanticMediaWiki', [], 'extension-repairs.php'),
        ]:
            options = [
                'run', '--rm', '-T', '--no-deps', '--user', 'www-data',
                '-e', 'MW_TESTWIKI_EXTENSION_SUITE=1', '-e', 'MW_CONFIG_FILE=/opt/catalogue-settings.php',
                '-e', f'MW_CATALOGUE_COMPONENT=extensions/{target}/extension.json',
                '-e', 'MW_CATALOGUE_EXTRA_COMPONENTS_JSON=' + json.dumps(extra),
                '-v', f'{ROOT / "docker/tests/catalogue-settings.php"}:/opt/catalogue-settings.php:ro',
                '-v', f'{ROOT / "docker/tests" / check}:/opt/{check}:ro',
                'init', 'php', 'maintenance/run.php',
            ]
            run(options + ['update', '--quick', '--wiki=testwiki'], check=True)
            run(options + [f'/opt/{check}', '--wiki=testwiki'], check=True)
        return 0
    finally:
        run(['down', '-v', '--remove-orphans'], check=True)


if __name__ == '__main__':
    raise SystemExit(main())
