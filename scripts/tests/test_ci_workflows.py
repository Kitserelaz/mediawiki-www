"""Check the CI/deployment trust boundary and required gates without running Docker."""
import json
import tempfile
from pathlib import Path
import shutil
import subprocess
import unittest

ROOT=Path(__file__).parents[2]

@unittest.skipUnless(shutil.which('ruby'), 'Ruby YAML parser is unavailable')
class WorkflowTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        def read(name):
            return json.loads(subprocess.check_output(['ruby','-ryaml','-rjson','-e',
                'puts JSON.generate(YAML.load_file(ARGV[0]))',str(ROOT/'.github/workflows'/name)],text=True))
        cls.update=read('system-update.yml')
        cls.ci=read('docker.yml'); cls.deploy=read('deploy.yml'); cls.arm=read('arm64.yml'); cls.catalogue=read('catalogue.yml')

    def test_update_diagnostics_cannot_publish(self):
        jobs = self.update['jobs']
        self.assertIn("(inputs.mode == 'release' || inputs.mode == 'auto')", jobs['stage']['if'])
        steps = jobs['test']['steps']
        cache = next(s['with'] for s in steps if 'cache-to' in s.get('with', {}))
        self.assertEqual(cache['target'], 'php-runtime')
        self.assertIn('type=gha', cache['cache-from'])
        catalogue = next(s for s in steps if s.get('id') == 'catalogue')
        self.assertIn('--update-selection', catalogue['run'])
        self.assertIn('--gate skin-render', catalogue['run'])
        self.assertNotIn('if', catalogue)
        self.assertTrue(any("inputs.mode != 'probe'" in s.get('if', '') and
                            'test-testwiki-extensions.py' in s.get('run', '') for s in steps))

    def test_cancel_ci_but_never_an_active_deployment(self):
        self.assertTrue(self.ci['concurrency']['cancel-in-progress'])
        self.assertNotIn('concurrency',self.deploy)
        self.assertFalse(self.deploy['jobs']['deploy']['concurrency']['cancel-in-progress'])
        self.assertNotIn('deploy',self.ci['jobs'])
        for name, job in self.ci['jobs'].items():
            self.assertIn('!cancelled()', job['if'], name)

    def test_push_and_manual_builds_share_branch_concurrency(self):
        group = self.ci['concurrency']['group']
        self.assertIn('github.workflow', group)
        self.assertIn('github.event.pull_request.number', group)
        self.assertIn('github.ref', group)
        self.assertNotIn('github.event_name', group)
        self.assertNotIn('github.sha', group)
        self.assertNotIn('github.run_id', group)

    def test_arm64_cancels_older_manual_runs_without_cancelling_other_workflows(self):
        self.assertTrue(self.arm['concurrency']['cancel-in-progress'])
        group = self.arm['concurrency']['group']
        self.assertIn('github.workflow', group)
        self.assertIn('github.ref', group)
        self.assertNotIn('github.run_id', group)
        self.assertNotEqual(self.arm['name'], self.ci['name'])
        self.assertEqual(self.deploy['jobs']['deploy']['concurrency']['group'], 'cloudwiki-production')

    def test_every_selected_required_job_is_a_dependency_of_gate(self):
        jobs=self.ci['jobs']; gate=jobs['gate']
        for required in ['checks','build','runtime','counter','integration','queues','upstream','production']:
            self.assertIn(required,gate['needs'])
        script=gate['steps'][0]['run']
        self.assertIn("results[name]['result'] != 'success'",script)
        self.assertIn('gate',jobs['publish']['needs'])
        self.assertIn('needs.gate.result',jobs['publish']['if'])

    def test_test_groups_are_independent_consumers_not_rebuilds(self):
        for name in ['runtime','counter','integration','queues','upstream','production']:
            job=self.ci['jobs'][name]
            self.assertEqual(job['needs'],['changes','build'])
            self.assertTrue(any(s.get('uses')=='./.github/actions/ci-images' for s in job['steps']))
            for step in job['steps']:
                self.assertNotIn('scripts/farm build',step.get('run',''))
                self.assertNotIn('docker buildx build',step.get('run',''))

    def test_advisory_catalogue_cannot_delay_or_fail_release(self):
        self.assertNotIn('catalogue', self.ci['jobs'])
        self.assertNotIn('catalogue', self.ci['jobs']['gate']['needs'])
        self.assertNotIn('catalogue', self.ci['jobs']['gate']['steps'][0]['run'])
        trigger = self.catalogue['on']['workflow_run']
        self.assertEqual(trigger['workflows'], ['Docker stack'])
        self.assertEqual(trigger['types'], ['completed'])
        select = self.catalogue['jobs']['select']
        for condition in ["conclusion == 'success'", "event == 'push'", "head_branch == 'main'", 'head_repository.full_name']:
            self.assertIn(condition, select['if'])
        steps = self.catalogue['jobs']['catalogue']['steps']
        self.assertEqual(steps[0]['with']['ref'], '${{ github.event.workflow_run.head_sha }}')
        download = next(s['with'] for s in steps if s.get('uses') == 'actions/download-artifact@v4')
        self.assertEqual(download['run-id'], '${{ github.event.workflow_run.id }}')
        self.assertEqual(download['name'], 'ci-images-farm')
        self.assertFalse(steps[0]['with']['persist-credentials'])
        self.assertEqual(self.catalogue['jobs']['catalogue']['permissions']['packages'], 'read')

    def test_only_gated_main_publish_can_promote_tested_image_cache(self):
        publish = self.ci['jobs']['publish']
        self.assertIn('gate', publish['needs'])
        for condition in ["needs.gate.result == 'success'", "github.event_name == 'push'", "github.ref == 'refs/heads/main'"]:
            self.assertIn(condition, publish['if'])
        self.assertEqual(publish['permissions']['packages'], 'write')

    def test_restore_stays_after_browser_data_creation(self):
        steps=self.ci['jobs']['integration']['steps']
        browser=next(i for i,s in enumerate(steps) if s.get('run')=='npm test --prefix docker/tests')
        restore=next(i for i,s in enumerate(steps) if s.get('run','').startswith('scripts/snapshot ci-restore'))
        self.assertLess(browser,restore)

    def test_discord_fixtures_are_prepared_before_starting_only_the_development_farm(self):
        steps = self.ci['jobs']['integration']['steps']
        setup = next(i for i, s in enumerate(steps)
                     if s.get('run') == 'python3 scripts/setup-dev.py --discord-browser-fixtures')
        start = next(i for i, s in enumerate(steps) if s.get('run', '').startswith('docker compose --profile dev up'))
        self.assertLess(setup, start)
        browser = next(s for s in steps if s.get('run') == 'npm test --prefix docker/tests')
        self.assertEqual(browser['env']['DISCORD_BROWSER_FIXTURES'], '1')
        for name, job in self.ci['jobs'].items():
            if name != 'integration':
                self.assertFalse(any('--discord-browser-fixtures' in s.get('run', '') for s in job['steps']))

    def test_legacy_docker_deploy_requires_explicit_dispatch_and_opt_in(self):
        self.assertEqual(set(self.deploy['on']), {'workflow_dispatch'})
        self.assertEqual(self.deploy['jobs']['prepare']['if'],
                         "github.event_name == 'workflow_dispatch' && vars.CLOUDWIKI_LEGACY_DOCKER_DEPLOY == 'true'")

    def test_privileged_handoff_accepts_only_trusted_successful_pushes(self):
        prepare=self.deploy['jobs']['prepare']
        steps=self.deploy['jobs']['deploy']['steps']
        download=steps[0]['with']
        self.assertEqual(download['run-id'],'${{ needs.prepare.outputs.run_id }}')
        selection = prepare['steps'][0]['with']['script']
        # With a manual dispatch the selected CI run is checked in the manifest step.
        self.assertIn("github.rest.actions.getWorkflowRun", selection)
        for condition in ["run.conclusion !== 'success'", "run.event !== 'push'", "run.head_branch !== 'main'",
                          "run.head_repository.full_name !== context.payload.repository.full_name",
                          "workflow_id: 'docker.yml'", "run.workflow_id !== workflow.id",
                          "run.head_sha !== process.env.PANEL_COMMIT", "main.sha !== run.head_sha"]:
            self.assertIn(condition, selection)
        self.assertIn("manifest['commit'] == os.environ['EXPECTED_COMMIT']",steps[1]['run'])
        self.assertEqual(self.deploy['jobs']['deploy']['environment']['name'],'production')

    def test_release_mode_defaults_to_auto_and_is_forwarded_to_the_deployer(self):
        setting = self.deploy['on']['workflow_dispatch']['inputs']['deployment_mode']
        self.assertEqual(setting['default'], 'auto')
        self.assertEqual(setting['options'], ['auto', 'online', 'maintenance'])
        operation = self.deploy['jobs']['deploy']['steps'][1]
        self.assertEqual(operation['env']['DEPLOYMENT_MODE'], "${{ inputs.deployment_mode || 'auto' }}")
        self.assertIn("mode=os.environ['DEPLOYMENT_MODE']", operation['run'])


    def test_ssh_credential_files_get_real_newlines(self):
        script=self.deploy['jobs']['deploy']['steps'][1]['run']
        printf='\n'.join(line for line in script.splitlines() if line.startswith('printf '))
        with tempfile.TemporaryDirectory() as directory:
            subprocess.run(['bash','-c',printf],env={'task_dir':directory,'DEPLOY_KEY':'dummy-key',
                           'KNOWN_HOSTS':'dummy-host'},check=True)
            self.assertEqual((Path(directory)/'key').read_bytes(),b'dummy-key\n')
            self.assertEqual((Path(directory)/'known_hosts').read_bytes(),b'dummy-host\n')
