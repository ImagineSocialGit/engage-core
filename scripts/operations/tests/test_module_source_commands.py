"""Run the real standalone commands with the installed Core Composer autoloader.

Only GitHub is replaced. Work happens in a disposable local checkout; no DB.
"""
import grp
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[3]


class ModuleSourceCommandsTest(unittest.TestCase):
    def setUp(self):
        self.assertTrue((ROOT / 'vendor/autoload.php').is_file(),
                        'Install Core Composer dependencies before running this test.')
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name) / 'core'
        self.root.mkdir()
        scripts = self.root / 'scripts'
        scripts.mkdir()
        for name in ('create-client.sh', 'init-client-local-env.sh',
                     'add-client-modules.sh', 'resolve-client-starter-package.php'):
            shutil.copy2(ROOT / 'scripts' / name, scripts / name)
        for name in ('config', 'docs', 'vendor', 'artisan'):
            (self.root / name).symlink_to(ROOT / name)
        (self.root / '.env').write_text('APP_ENV=local\n')
        self.client = self.root / 'client' / 'source-test'
        (self.client / 'config').mkdir(parents=True)
        (self.client / 'config/client.php').write_text("<?php return ['key' => 'source-test'];\n")
        self.modules = self.client / 'config/modules.php'
        self.modules.write_text("<?php return ['enabled' => ['tasks']];\n")
        bin_dir = Path(temp.name) / 'bin'
        bin_dir.mkdir()
        gh = bin_dir / 'gh'
        gh.write_text('#!/bin/sh\ncase "$1 $2" in\n  "auth status") exit 0;;\n'
                      '  "repo view") exit 1;;\n  *) exit 99;;\nesac\n')
        gh.chmod(0o755)
        self.env = {k: v for k, v in os.environ.items()
                    if not k.startswith(('GIT_', 'ENGAGE_LOCAL_', 'ENGAGE_CORE_'))}
        self.env.update(PATH=str(bin_dir) + os.pathsep + os.environ['PATH'],
                        ENGAGE_CORE_WEB_GROUP=grp.getgrgid(os.getgid()).gr_name)
        for args in (('init', '-q'), ('config', 'user.name', 'Fixture'),
                     ('config', 'user.email', 'fixture@example.test')):
            subprocess.run(['git', '-C', str(self.root), *args], env=self.env, check=True)

    def invoke(self, script, *args):
        return subprocess.run(['bash', str(self.root / 'scripts' / script), *args],
                              cwd=self.root, env=self.env, text=True,
                              capture_output=True, timeout=30, check=False)

    def assert_success(self, result):
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_explicit_module_creation_preview_loads_platform_definitions(self):
        result = self.invoke('create-client.sh', 'new-source-test', 'America/Chicago',
                             '--modules', 'forms', '--skip-local-bootstrap', '--dry-run')
        self.assert_success(result)
        self.assertRegex(result.stdout, r'(?m)^\s*Optional modules:\s+forms\s*$')
        self.assertFalse((self.root / 'client/new-source-test').exists())
        self.assertEqual([], list((self.root / 'client').glob('.new-source-test.creating.*')))
        invalid = self.invoke('create-client.sh', 'new-source-test', 'America/Chicago',
                              '--modules', 'not_a_real_module', '--dry-run')
        self.assertNotEqual(0, invalid.returncode)
        self.assertIn('not_a_real_module', invalid.stderr)

    def test_local_environment_preview_loads_platform_definitions_without_writing(self):
        before = (self.root / '.env').read_bytes()
        self.modules.write_text("<?php return ['enabled' => ['forms']];\n")
        result = self.invoke('init-client-local-env.sh', 'source-test', '--dry-run', '--no-select')
        self.assert_success(result)
        self.assertFalse((self.client / '.env').exists())
        self.assertEqual(before, (self.root / '.env').read_bytes())

    def test_module_addition_updates_only_disposable_client_source(self):
        before = (self.root / '.env').read_bytes()
        result = self.invoke('add-client-modules.sh', 'source-test', 'forms')
        self.assert_success(result)
        values = subprocess.check_output(['php', '-r',
            'echo json_encode((require $argv[1])["enabled"]);', str(self.modules)], text=True)
        self.assertEqual({'tasks', 'forms'}, set(json.loads(values)))
        self.assertFalse((self.client / '.env').exists())
        self.assertEqual(before, (self.root / '.env').read_bytes())
