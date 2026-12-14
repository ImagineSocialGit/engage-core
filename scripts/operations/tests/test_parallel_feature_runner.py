"""Pure runner contract tests; no privileged SQL or PHP processes are started."""
from collections import Counter
from importlib.util import module_from_spec, spec_from_file_location
from pathlib import Path
import tempfile
import unittest
import xml.etree.ElementTree as ET


SCRIPT = Path(__file__).resolve().parents[2] / 'test-feature-parallel.py'
# operations/tests -> operations -> scripts
SPEC = spec_from_file_location('parallel_feature_runner', SCRIPT)
runner = module_from_spec(SPEC)
SPEC.loader.exec_module(runner)


class ParallelFeatureRunnerTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)

    def add_class(self, name, methods=('test_one',), content=''):
        cls = runner.PREFIX + name
        file = self.root / ('tests/Feature/' + name.replace('\\', '/') + '.php')
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_text('<?php\n' + content)
        return Counter(cls + '::' + method for method in methods)

    def test_shards_preserve_whole_classes_and_group_schema_transitions(self):
        cases = Counter()
        for index in range(8):
            cases.update(self.add_class(f'Ordinary\\Case{index}', ('test_one', 'test_two')))
        for name in ('Mortgage\\First', 'Mortgage\\Second'):
            cases.update(self.add_class(name, content="protected function additionalTestMigrationModuleKeys(): array { return ['mortgage']; }"))
        for cls in runner.DESTRUCTIVE:
            cases.update(self.add_class(cls[len(runner.PREFIX):]))
        groups = runner.shard_cases(cases, 4, self.root)
        self.assertEqual(4, len(groups))
        self.assertEqual(list(runner.DESTRUCTIVE), groups[-1][-3:])
        self.assertEqual([runner.PREFIX + 'Mortgage\\First', runner.PREFIX + 'Mortgage\\Second'], groups[-1][:2])
        self.assertEqual(Counter({name.split('::')[0]: 1 for name in cases}), Counter(cls for group in groups for cls in group))
        self.assertTrue(all(group for group in groups))

    def test_no_special_classes_uses_every_worker(self):
        cases = Counter()
        for index in range(8):
            cases.update(self.add_class(f'Ordinary\\Case{index}'))
        self.assertEqual([2, 2, 2, 2], list(map(len, runner.shard_cases(cases, 4, self.root))))

    def test_unknown_schema_override_fails_closed(self):
        cases = self.add_class('Unknown', content='function additionalTestMigrationModuleKeys(): array { return $this->profile(); }')
        with self.assertRaises(RuntimeError):
            runner.shard_cases(cases, 1, self.root)

    def test_discovery_keeps_datasets_and_rejects_duplicates(self):
        cls = runner.PREFIX + 'Example'
        text = f'Available test(s):\n - {cls}::test_it with data set #0\n - {cls}::test_it with data set #1\n'
        self.assertEqual(2, sum(runner.discover(text).values()))
        with self.assertRaises(RuntimeError):
            runner.discover(text + f' - {cls}::test_it with data set #0\n')

    def report(self, *cases):
        path = self.root / 'worker-1.xml'
        suite = ET.Element('testsuite')
        for cls, name, state in cases:
            element = ET.SubElement(suite, 'testcase', {'class': cls, 'name': name, 'time': '0.4', 'assertions': '2'})
            if state:
                ET.SubElement(element, state)
        ET.ElementTree(suite).write(path)
        return path

    def test_report_matches_method_inventory_and_accepts_only_named_live_sms_skip(self):
        cls = runner.PREFIX + 'Example'
        skip_name = 'test_it_sends_a_real_telnyx_sms'
        expected = Counter([cls + '::test_one with data set #0', cls + '::test_one with data set #1', runner.SKIP + '::' + skip_name])
        path = self.report((cls, 'test_one with data set #0', None), (cls, 'test_one with data set #1', None), (runner.SKIP, skip_name, 'skipped'))
        self.assertEqual((3, 6, 1), runner.read_report(path, expected))
        for unexpected in ('skipped', 'failure', 'error'):
            path = self.report((cls, 'test_one with data set #0', unexpected), (cls, 'test_one with data set #1', None), (runner.SKIP, skip_name, 'skipped'))
            with self.assertRaises(RuntimeError):
                runner.read_report(path, expected)
        path = self.report((cls, 'test_wrong', None), (cls, 'test_one with data set #1', None), (runner.SKIP, skip_name, 'skipped'))
        with self.assertRaises(RuntimeError):
            runner.read_report(path, expected)
        with self.assertRaises(RuntimeError):
            runner.read_report(path, Counter([cls + '::test_one']))

    def test_timing_hints_capped_and_require_matching_inventory(self):
        cls = runner.PREFIX + 'Example'
        path = self.report((cls, 'test_one', None))
        tree = ET.parse(path)
        tree.find('testcase').set('time', '45')
        tree.write(path)
        expected = Counter([cls + '::test_one'])
        self.assertEqual({cls: 3.0}, runner.measured_class_seconds(self.root, expected))
        with self.assertRaises(RuntimeError):
            runner.measured_class_seconds(self.root, Counter([cls + '::test_one', cls + '::test_two']))

    def test_worker_configuration_overrides_shared_services_and_keeps_only_assigned_classes(self):
        cases = self.add_class('Example')
        cls = next(iter(cases)).split('::')[0]
        config = self.root / 'phpunit.xml'
        config.write_text('<phpunit><testsuites><testsuite name="Feature"><directory>tests/Feature</directory></testsuite></testsuites><php><env name="DB_DATABASE" value="shared"/></php></phpunit>')
        runner.configure(config, 'ephemeral', 'synthetic', [cls])
        xml = ET.parse(config)
        self.assertEqual('tests/Feature/Example.php', xml.find('.//testsuite/file').text)
        env = {item.get('name'): (item.get('value'), item.get('force')) for item in xml.findall('.//php/env')}
        for key, value in {'DB_DATABASE':'ephemeral', 'DB_USERNAME':'ephemeral', 'DB_PASSWORD':'synthetic', 'DB_URL':'', 'CLIENT_KEY':'', 'TELNYX_REAL_SEND_TEST':'false', 'REDIS_PORT':'1'}.items():
            self.assertEqual((value, 'true'), env[key])
        self.assertEqual(0o600, config.stat().st_mode & 0o777)

    def test_external_symlinks_are_rejected(self):
        with tempfile.TemporaryDirectory() as external:
            (self.root / 'outside').symlink_to(external)
            with self.assertRaises(RuntimeError):
                runner.safe_links(self.root)


if __name__ == '__main__':
    unittest.main()
