"""Real Git descriptors and source-only composition, with Composer transport isolated."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'lib'))
import onboarding_packages as onboarding
import package_workflow as workflow

OWNER = 'ImagineSocialGit'


class OnboardingPackageTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name) / 'engage-core'
        self.root.mkdir()
        self.scaffold = self.root / 'client/.sample.creating.fixture'
        (self.scaffold / 'config').mkdir(parents=True)
        (self.scaffold / 'config/modules.php').write_text("<?php return ['enabled' => ['forms']];\n")
        (self.scaffold / '.gitignore').write_text('.env\n')
        patch = mock.patch.object(onboarding, 'builtin_keys', return_value={'core', 'forms'})
        patch.start()
        self.addCleanup(patch.stop)
        self.library = self.package('engage-fixture-lib', 'library')
        self.vertical = self.package('engage-fixture-group', 'vertical-group',
                                     modules=['fixture_a', 'fixture_b'], requires=[self.library['name']])

    def git(self, path, *args):
        return subprocess.check_output(['git', '-C', str(path), *args], text=True).strip()

    def package(self, slug, kind, *, modules=None, requires=(), platform='core'):
        folder = self.root.parent / slug
        descriptor = workflow.make_descriptor(slug, kind, OWNER, platform, modules)
        files = workflow.package_contents(descriptor, 'Fixture')
        composer = json.loads(files['composer.json'])
        composer['require'].update({name: 'dev-main' for name in requires})
        files['composer.json'] = json.dumps(composer)
        for relative, contents in files.items():
            path = folder / relative
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(contents)
        self.git(folder, 'init', '-q', '-b', 'main')
        self.git(folder, 'config', 'user.name', 'Fixture')
        self.git(folder, 'config', 'user.email', 'fixture@example.test')
        self.git(folder, 'remote', 'add', 'origin', f'git@github.com:{OWNER}/{slug}.git')
        self.git(folder, 'add', '.')
        self.git(folder, 'commit', '-qm', 'fixture')
        return {'name': descriptor['name'], 'commit': self.git(folder, 'rev-parse', 'HEAD')}

    def selected(self, modules=None):
        return {'schema': 1, 'packages': [self.library, self.vertical],
                'modules': ['fixture_b'] if modules is None else modules}

    def lock(self, pins=None):
        pins = pins or [self.library, self.vertical]
        return {'packages': [{'name': row['name'], 'source': {'type': 'git',
                 'url': f'https://github.com/{OWNER}/{row["name"].split("/")[1]}.git',
                 'reference': row['commit']}} for row in pins], 'packages-dev': []}

    def test_catalog_uses_owner_declarations_dependencies_and_independent_module_choices(self):
        self.package('engage-seo-fixture', 'vertical', platform='seo')
        (self.root.parent / 'engage-no-descriptor').mkdir()
        catalog = onboarding.discover(self.root, OWNER)
        self.assertEqual([], catalog['unavailable'])
        self.assertEqual({self.library['name'], self.vertical['name']}, {r['name'] for r in catalog['packages']})
        row = next(r for r in catalog['packages'] if r['name'] == self.vertical['name'])
        self.assertEqual(['fixture_a', 'fixture_b'], row['module_keys'])
        self.assertEqual([self.library['name']], row['requires'])
        self.assertEqual(self.vertical['commit'], row['commit'])
        self.assertNotIn('environment', row)

    def test_dirty_or_wrong_source_cannot_enter_selected_plan(self):
        path = self.root.parent / self.vertical['name'].split('/')[1]
        (path / 'untracked').write_text('drift')
        catalog = onboarding.discover(self.root, OWNER)
        self.assertIn(path.name, catalog['unavailable'])
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'source_dirty'):
            onboarding.plan(self.root, OWNER, self.selected())
        (path / 'untracked').unlink()
        raw = self.selected()
        raw['packages'][1] = {**self.vertical, 'commit': '0'*40}
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'revision_changed'):
            onboarding.plan(self.root, OWNER, raw)

    def test_missing_dependency_unknown_module_and_builtin_collision_are_blocked(self):
        raw = self.selected()
        raw['packages'] = [self.vertical]
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'dependency_missing'):
            onboarding.plan(self.root, OWNER, raw)
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'external_module_unavailable'):
            onboarding.plan(self.root, OWNER, self.selected(['unknown']))
        with mock.patch.object(onboarding, 'builtin_keys', return_value={'fixture_a'}):
            with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'module_collision'):
                onboarding.plan(self.root, OWNER, self.selected())

    def test_dry_run_does_not_write_or_contact_remote(self):
        original = (self.scaffold / 'config/modules.php').read_bytes()
        with mock.patch.object(onboarding, 'verify_published') as remote:
            result = onboarding.compose(self.root, OWNER, self.scaffold, 'sample', self.selected(), dry_run=True)
        remote.assert_not_called()
        self.assertFalse(result['lock_verified'])
        self.assertFalse((self.scaffold / 'composer.json').exists())
        self.assertEqual(original, (self.scaffold / 'config/modules.php').read_bytes())

    def test_composition_writes_managed_source_only_and_checks_published_refs(self):
        real = onboarding.command
        calls = []
        def command(argv, cwd, **kwargs):
            if argv[0] == 'composer':
                calls.append(argv)
                if argv[1] == 'update':
                    (cwd / 'composer.lock').write_text(json.dumps(self.lock()))
                return ''
            return real(argv, cwd, **kwargs)
        with mock.patch.object(onboarding, 'verify_published') as remote, \
             mock.patch.object(onboarding, 'command', side_effect=command):
            result = onboarding.compose(self.root, OWNER, self.scaffold, 'sample', self.selected())
        self.assertTrue(result['lock_verified'])
        self.assertEqual(2, remote.call_count)
        for flag in ('--no-install', '--no-scripts', '--no-plugins'):
            self.assertIn(flag, calls[0])
        manifest = (self.scaffold / 'config/client_packages.php').read_text()
        self.assertIn('FixtureAPackage::moduleDefinition()', manifest)
        self.assertIn('FixtureBPackage::moduleDefinition()', manifest)
        actual = real(['php', '-r', 'echo json_encode((require $argv[1])["enabled"]);',
                       str(self.scaffold / 'config/modules.php')], self.root)
        self.assertEqual(['forms', 'fixture_b'], json.loads(actual))
        self.assertFalse((self.scaffold / '.env').exists())
        self.assertFalse((self.scaffold / 'vendor').exists())
        self.assertIn('/vendor/', (self.scaffold / '.gitignore').read_text().splitlines())
        registry = json.loads((self.scaffold / 'config/client_package_registry.json').read_text())
        self.assertEqual(manifest, workflow.manifest_php(registry))

    def test_lock_rejects_unreviewed_missing_and_changed_packages(self):
        pins = {row['name']: row['commit'] for row in self.selected()['packages']}
        onboarding.verify_lock(self.lock(), OWNER, pins)
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'package_missing'):
            onboarding.verify_lock(self.lock([self.vertical]), OWNER, pins)
        changed = self.lock()
        changed['packages'][0]['source']['reference'] = 'f'*40
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'revision_changed'):
            onboarding.verify_lock(changed, OWNER, pins)
        extra = self.lock()
        extra['packages'].append({'name': 'imagine-social/engage-unreviewed'})
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'unreviewed_package'):
            onboarding.verify_lock(extra, OWNER, pins)

    def test_conflicting_preset_manifest_is_never_overwritten(self):
        path = self.scaffold / 'config/client_packages.php'
        path.write_text('custom')
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'package_conflict'):
            onboarding.compose(self.root, OWNER, self.scaffold, 'sample', self.selected(), dry_run=True)
        self.assertEqual('custom', path.read_text())

    def test_fresh_install_uses_locked_sources_without_touching_client_source(self):
        raw = self.selected()
        real = onboarding.command
        def resolve(argv, cwd, **kwargs):
            if argv[0] == 'composer':
                if argv[1] == 'update':
                    (cwd / 'composer.lock').write_text(json.dumps(self.lock()))
                return ''
            return real(argv, cwd, **kwargs)
        with mock.patch.object(onboarding, 'verify_published'), mock.patch.object(onboarding, 'command', side_effect=resolve):
            onboarding.compose(self.root, OWNER, self.scaffold, 'sample', raw)
        client = self.root / 'client/sample'
        self.scaffold.rename(client)
        self.git(client, 'init', '-q', '-b', 'main')
        self.git(client, 'config', 'user.name', 'Fixture')
        self.git(client, 'config', 'user.email', 'fixture@example.test')
        self.git(client, 'add', '.')
        self.git(client, 'commit', '-qm', 'fixture')
        def install(argv, cwd, **kwargs):
            if argv[0] == 'composer':
                if argv[1] == 'install':
                    self.assertIn('--no-scripts', argv)
                    self.assertIn('--no-plugins', argv)
                    self.assertNotEqual(client, cwd)
                    (cwd / 'vendor/composer').mkdir(parents=True)
                    (cwd / 'vendor/composer/installed.json').write_text(json.dumps(self.lock()))
                    (cwd / 'vendor/autoload.php').write_text('<?php')
                return ''
            return real(argv, cwd, **kwargs)
        with mock.patch.object(onboarding, 'command', side_effect=install):
            result = onboarding.install_fresh(self.root, OWNER, 'sample')
        self.assertTrue(result['vendor_installed'])
        self.assertTrue((client / 'vendor/autoload.php').is_file())
        self.assertEqual('', self.git(client, 'status', '--porcelain'))
        self.assertFalse((client / '.env').exists())
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'vendor_already_exists'):
            onboarding.install_fresh(self.root, OWNER, 'sample')

    def test_source_lock_rejects_a_second_framework(self):
        raw = self.lock()
        raw['packages'].append({'name': 'illuminate/support'})
        with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'framework_shadow'):
            onboarding.verify_lock(raw, OWNER, {row['name']: row['commit'] for row in self.selected()['packages']})

    def test_publication_requires_exact_main_ref(self):
        pins, _, _, paths = onboarding.plan(self.root, OWNER, self.selected())
        with mock.patch.object(onboarding, 'command', return_value='0'*40 + '\trefs/heads/main'):
            with self.assertRaisesRegex(onboarding.OnboardingBlocked, 'not_published'):
                onboarding.verify_published(OWNER, pins, paths)


if __name__ == '__main__':
    unittest.main()
