#!/usr/bin/env python3
"""Run the complete committed Core Feature inventory in isolated local workers."""
from __future__ import annotations

import argparse
import math
from collections import Counter
import os
from pathlib import Path
import re
import secrets
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import xml.etree.ElementTree as ET


ROOT = Path(__file__).resolve().parents[1]


def git_environment():
    # Never let an inherited hook environment redirect source discovery.
    return {key: value for key, value in os.environ.items() if not key.startswith('GIT_')}


def source_revision(source: Path) -> str:
    def git(*args):
        return command(['git', *args], cwd=source, env=git_environment()).strip()
    if Path(git('rev-parse', '--show-toplevel')).resolve() != source:
        raise RuntimeError('Expected an independent Core Git checkout')
    if git('status', '--porcelain=v1', '--untracked-files=all', '--ignore-submodules=none'):
        raise RuntimeError('Parallel Feature validation requires a clean committed checkout')
    return git('rev-parse', 'HEAD')


PREFIX = 'Tests\\Feature\\'
SKIP = PREFIX + 'Integrations\\Messaging\\Sms\\Telnyx\\TelnyxSmsProviderRealSendTest'


def command(args, *, cwd=None, env=None, data=None):
    result = subprocess.run(args, cwd=cwd, env=env, input=data, text=True,
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    if result.returncode:
        # SQL and environment may include ephemeral credentials. Never echo them.
        raise RuntimeError(f'{Path(args[0]).name} command failed (exit {result.returncode})')
    return result.stdout


def discover(output: str) -> Counter:
    cases = Counter()
    for line in output.splitlines():
        line = line.strip()
        if line.startswith('- '):
            name = line[2:]
            if not name.startswith(PREFIX) or '::' not in name:
                raise RuntimeError(f'Unexpected PHPUnit discovery entry: {name}')
            cases[name] += 1
    if not cases or any(count != 1 for count in cases.values()):
        raise RuntimeError('Empty or duplicate PHPUnit discovery')
    return cases


def measured_class_seconds(evidence: Path, cases: Counter) -> dict[str, float]:
    # Failed runs can provide timing hints, never passing qualification evidence.
    # Require complete class coverage and finite durations before using the hints.
    expected = Counter(name.split('::', 1)[0] for name in cases)
    observed = Counter()
    seconds = Counter()
    reports = sorted(evidence.glob('worker-*.xml'))
    if not reports:
        raise RuntimeError('No previous worker JUnit reports found')
    for report in reports:
        for case in ET.parse(report).getroot().iter('testcase'):
            cls = (case.get('class') or case.get('classname') or '').replace('.', '\\')
            try:
                duration = float(case.get('time', 'nan'))
            except ValueError as exc:
                raise RuntimeError('Invalid previous JUnit duration') from exc
            if not math.isfinite(duration) or duration < 0:
                raise RuntimeError('Invalid previous JUnit duration')
            observed[cls] += 1
            # First-test migration rebuilds are charged to whichever class
            # happens to run next. Do not treat those outliers as intrinsic
            # class cost when distributing ordinary transactional tests.
            seconds[cls] += min(duration, 3.0)
    if observed != expected:
        raise RuntimeError('Previous JUnit reports do not cover the same test classes/counts')
    return dict(seconds)


# These are the three current tests that deliberately mutate the physical
# schema. Keep them after the optional-schema group, so no ordinary test
# pays for returning from a reduced or destroyed schema to the full profile.
DESTRUCTIVE = (
    PREFIX + 'Modules\\ModulesUninstallCommandTest',
    PREFIX + 'Install\\EngageInstallCommandTest',
    PREFIX + 'Install\\EngageRefreshCommandTest',
)


def shard_cases(cases: Counter, jobs: int, source: Path, measured=None) -> list[list[str]]:
    classes = Counter(name.split('::', 1)[0] for name in cases)
    if len(classes) < jobs:
        raise RuntimeError('More workers than test classes')
    # Discover explicit profile overrides from committed test sources. The
    # current four Mortgage classes use the same additional schema. This is
    # intentionally a scheduling heuristic, not a PHP parser or a production
    # admission rule. Group matching literal declarations contiguously.
    profiles = {}
    for cls in classes:
        relative = 'tests/Feature/' + cls[len(PREFIX):].replace('\\', '/') + '.php'
        code = (source / relative).read_text()
        if cls in DESTRUCTIVE:
            continue
        for method in ('additionalTestMigrationModuleKeys', 'isolatedTestMigrationModuleKeys'):
            if re.search(r'\bfunction\s+' + method + r'\s*\(', code):
                match = re.search(r'\bfunction\s+' + method + r'\s*\(\s*\)\s*:\s*\??array\s*\{\s*return\s*(\[[^\]]*\]|null)\s*;', code)
                if not match:
                    raise RuntimeError(f'Unrecognized migration profile override: {cls}')
                profile = (method, re.sub(r'\s+', '', match.group(1)))
                profiles.setdefault(profile, []).append(cls)
    special = [cls for profile in sorted(profiles) for cls in sorted(profiles[profile])]
    special += [cls for cls in DESTRUCTIVE if cls in classes]
    if len(special) != len(set(special)):
        raise RuntimeError('Class has multiple migration profile overrides; review scheduling')
    ordinary = [cls for cls in classes if cls not in special]
    ordinary_jobs = max(1, jobs - bool(special))
    if len(ordinary) < ordinary_jobs:
        raise RuntimeError('Not enough ordinary classes for selected workers')
    def weight(cls):
        # No serial first-test setup costs are used in ordinary lanes.
        return max(0.035 * classes[cls], measured[cls]) if measured is not None else classes[cls]
    groups = [[] for _ in range(ordinary_jobs)]
    loads = [0.0] * ordinary_jobs
    counts = [0] * ordinary_jobs
    for cls in sorted(ordinary, key=lambda cls: (-weight(cls), cls)):
        index = min(range(ordinary_jobs), key=lambda i: (loads[i], counts[i], i))
        groups[index].append(cls)
        loads[index] += weight(cls)
        counts[index] += classes[cls]
    groups = [sorted(group) for group in groups]
    if jobs == 1:
        groups[0].extend(special)
    elif special:
        groups.append(special)
    if Counter(cls for group in groups for cls in group) != Counter({cls: 1 for cls in classes}):
        raise RuntimeError('Class partition mismatch')
    print(f'Schema-aware scheduling: {len(ordinary)} ordinary classes; '
          f'{len(special)} profile-changing/destructive classes in final lane', flush=True)
    return groups


def configure(path: Path, database: str, password: str, classes=None):
    tree = ET.parse(path)
    root = tree.getroot()
    php = root.find('php')
    if php is None:
        raise RuntimeError('PHPUnit environment section missing')
    # Only synthetic settings; never read the real .env or .env.testing.
    values = {
        'APP_ENV': 'testing', 'DB_CONNECTION': 'mysql', 'DB_HOST': '127.0.0.1',
        'DB_PORT': '3306', 'DB_DATABASE': database, 'DB_USERNAME': database,
        'DB_PASSWORD': password, 'DB_URL': '', 'DB_SOCKET': '',
        'CLIENT_KEY': '', 'TELNYX_REAL_SEND_TEST': 'false',
        'CACHE_STORE': 'array', 'SESSION_DRIVER': 'array', 'QUEUE_CONNECTION': 'sync',
        'MAIL_MAILER': 'array', 'REDIS_HOST': '127.0.0.1', 'REDIS_PORT': '1',
        'REDIS_URL': '', 'REDIS_PREFIX': database + ':',
        'CACHE_PREFIX': database + ':cache:', 'HORIZON_PREFIX': database + ':horizon:',
        'APP_URL': 'http://engagecore.test', 'ROOT_DOMAIN': 'engagecore.test',
    }
    for key, value in values.items():
        nodes = php.findall(f"env[@name='{key}']")
        if len(nodes) > 1:
            raise RuntimeError(f'Duplicate PHPUnit environment setting: {key}')
        node = nodes[0] if nodes else ET.SubElement(php, 'env', {'name': key})
        node.set('value', value)
        node.set('force', 'true')
    if classes is not None:
        suites = root.find('testsuites')
        if suites is None:
            raise RuntimeError('No configured test suites')
        suites.clear()
        suite = ET.SubElement(suites, 'testsuite', {'name': 'Feature'})
        for cls in classes:
            relative = 'tests/Feature/' + cls[len(PREFIX):].replace('\\', '/') + '.php'
            if not (path.parent / relative).is_file():
                raise RuntimeError(f'Cannot locate class source: {relative}')
            ET.SubElement(suite, 'file').text = relative
    tree.write(path, encoding='UTF-8', xml_declaration=True)
    path.chmod(0o600)


def safe_links(root: Path):
    for path in root.rglob('*'):
        if path.is_symlink() and (not path.exists() or not path.resolve().is_relative_to(root)):
            raise RuntimeError(f'External or broken source symlink: {path.relative_to(root)}')


def copy_workspace(source: Path, workspace: Path, revision: str):
    workspace.mkdir(mode=0o700)
    with tempfile.TemporaryFile() as archive:
        subprocess.run(['git', 'archive', '--format=tar', revision], cwd=source,
                       stdout=archive, env=git_environment(), check=True)
        archive.seek(0)
        subprocess.run(['tar', '-xf', '-', '-C', str(workspace)], stdin=archive, check=True)
    # A checkout can legitimately track .env.testing. Its values may still
    # select the ordinary test database or contain local credentials. Never
    # load them in a worker. Keep the reference templates for catalog tests.
    # Only the private exported workspace is changed, never the source tree.
    for path in sorted(workspace.glob('.env*')):
        if path.name != '.env' and not path.name.startswith('.env.'):
            continue
        if path.name.endswith('.example') or path.name == '.env.example':
            continue
        if not (path.is_symlink() or path.is_file()):
            raise RuntimeError(f'Unexpected environment path type: {path.name}')
        path.unlink()
        print(f'{workspace.name}: excluded tracked runtime environment {path.name}', flush=True)
    safe_links(workspace)
    # Composer autoload paths are rooted in the copied vendor directory, not a
    # symlink to the original vendor. Never share mutable fixture source files.
    for relative in ('vendor', 'public/build'):
        src = source / relative
        if relative == 'public/build' and not src.exists():
            continue
        if not src.is_dir() or src.is_symlink():
            raise RuntimeError(f'Expected a real directory: {src}')
        target = workspace / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        if target.exists():
            raise RuntimeError(f'Unexpected tracked build/dependency directory: {relative}')
        subprocess.run(['cp', '-a', '--reflink=auto', str(src), str(target)], check=True)
    for relative in ('bootstrap/cache', 'storage/app/private', 'storage/app/public',
                     'storage/framework/cache/data', 'storage/framework/sessions',
                     'storage/framework/views', 'storage/logs', 'client', '.benchmark-home'):
        (workspace / relative).mkdir(parents=True, exist_ok=True)
    if any((workspace / name).exists() or (workspace / name).is_symlink()
           for name in ('.env', '.env.testing')):
        raise RuntimeError('Runtime environment isolation failed')
    # No actual client checkout is an input to the default Core suite.
    if any((workspace / 'client').iterdir()):
        raise RuntimeError('Unexpected client checkout content in Core Git export')
    safe_links(workspace)


def worker_env(workspace, scratch):
    # No inherited DB URL, provider key, client selector, cache override, etc.
    return {'PATH': os.environ['PATH'], 'HOME': str(workspace / '.benchmark-home'),
            'TMPDIR': str(scratch), 'LANG': 'C.UTF-8', 'TZ': 'UTC'}


def read_report(report: Path, expected: Counter):
    root = ET.parse(report).getroot()
    cases = list(root.iter('testcase'))
    def class_name(case):
        return (case.get('class') or case.get('classname') or '').replace('.', '\\')
    classes = Counter(class_name(case) for case in cases)
    expected_classes = Counter(name.split('::', 1)[0] for name in expected)
    if classes != expected_classes:
        raise RuntimeError(f'JUnit class coverage mismatch in {report.name}: {len(cases)} cases versus {sum(expected.values())}')
    def method(name):
        # PHPUnit data-provider labels follow the base PHP method name.
        match = re.match(r'[A-Za-z_][A-Za-z_0-9]*', name or '')
        if not match:
            raise RuntimeError(f'Missing or invalid PHPUnit method in {report.name}')
        return match.group()
    expected_methods = Counter()
    for name, count in expected.items():
        cls, case = name.split('::', 1)
        expected_methods[(cls, method(case))] += count
    if Counter((class_name(case), method(case.get('name'))) for case in cases) != expected_methods:
        raise RuntimeError(f'JUnit method coverage mismatch in {report.name}')
    skips = [case for case in cases if case.find('skipped') is not None]
    if any(class_name(case) != SKIP or
           case.get('name') != 'test_it_sends_a_real_telnyx_sms' for case in skips):
        raise RuntimeError(f'Unexpected skipped test in {report.name}')
    if any(case.find('failure') is not None or case.find('error') is not None for case in cases):
        raise RuntimeError(f'JUnit reports failures in {report.name}')
    return len(cases), sum(int(case.get('assertions', '0')) for case in cases), len(skips)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, default=ROOT)
    parser.add_argument('--jobs', type=int, default=4, choices=range(1, 9))
    parser.add_argument('--expected-tests', type=int, help='Optional exact inventory pin for comparative runs')
    parser.add_argument('--previous-evidence', type=Path, help='Previous worker JUnit reports for timing-only shard balancing')
    args = parser.parse_args()
    if os.geteuid() == 0:
        raise RuntimeError('Run as the ordinary development user, not root')
    os.umask(0o077)
    source = args.root.resolve(strict=True)
    php = shutil.which('php')
    if php is None or not (source / 'vendor/autoload.php').is_file():
        raise RuntimeError('Installed local PHP and Composer dependencies required')
    revision = source_revision(source)
    if (source / 'bootstrap/cache/config.php').exists():
        raise RuntimeError('Use an uncached development checkout; no cache was removed')
    # Local socket only. Authenticate sudo in the invoking terminal first.
    mysql = ['sudo', '-n', 'mysql', '--no-defaults', '--protocol=socket', '-uroot',
             '--batch', '--skip-column-names']
    # Do not request a password from a noninteractive publication hook.
    if subprocess.run(['sudo', '-n', '-v'], stdin=subprocess.DEVNULL).returncode:
        raise RuntimeError('Local MySQL administration needs sudo -v in the invoking terminal; or explicitly select serial validation')
    if command(mysql, data='SELECT @@port;\n').strip() != '3306':
        raise RuntimeError('Expected the local MySQL server on port 3306')
    output = Path(tempfile.mkdtemp(prefix='engage-core-parallel-'))
    print(f'Revision: {revision}\nPrivate Feature validation evidence: {output}', flush=True)
    token = secrets.token_hex(8)
    workspaces, databases, accounts, processes = [], [], [], []
    started = time.monotonic()
    try:
        print('Core-only Feature validation: no client repositories copied', flush=True)
        workers = []
        for i in range(args.jobs):
            workspace = output / f'worker-{i+1}'
            workspaces.append(workspace)
            copy_workspace(source, workspace, revision)
            # Outside Laravel's base_path: tests asserting absolute external
            # temporary paths must not receive project-relative display paths.
            scratch = output / f'worker-{i+1}-tmp'
            workspaces.append(scratch)
            scratch.mkdir(mode=0o700)
            database = f'engagecoretestp{token}{i+1}'  # alphanumeric, no grant wildcards
            password = secrets.token_hex(24)
            # Strict creation: never adopt existing databases or accounts.
            command(mysql, data=f'CREATE DATABASE `{database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n')
            databases.append(database)
            for host in ('localhost', '127.0.0.1'):
                account = f"'{database}'@'{host}'"
                command(mysql, data=f"CREATE USER {account} IDENTIFIED BY '{password}';\n")
                accounts.append(account)
                command(mysql, data=f'GRANT ALL PRIVILEGES ON `{database}`.* TO {account};\n')
            config = workspace / 'phpunit.xml'
            configure(config, database, password)
            env = worker_env(workspace, scratch)
            # Verify the actual TCP connection and copied autoloader before any
            # test is allowed to execute. Password is supplied only via env.
            probe = r'''require 'vendor/autoload.php';
            $p = new PDO('mysql:host=127.0.0.1;port=3306;dbname='.getenv('BENCH_DB'), getenv('BENCH_DB'), getenv('BENCH_PW'));
            $r = $p->query('SELECT DATABASE(), CURRENT_USER()')->fetch(PDO::FETCH_NUM);
            if ($r[0] !== getenv('BENCH_DB') || !str_starts_with($r[1], getenv('BENCH_DB').'@')) exit(1);
            if (!str_starts_with((new ReflectionClass(Tests\TestCase::class))->getFileName(), getcwd().'/tests/')) exit(2);
            echo 'ok';'''
            if command([php, '-r', probe], cwd=workspace,
                       env={**env, 'BENCH_DB': database, 'BENCH_PW': password}).strip() != 'ok':
                raise RuntimeError('Worker database/source preflight failed')
            workers.append((workspace, database, password, env))
        base = [php, 'vendor/bin/phpunit', '--colors=never']
        def list_cases(worker):
            workspace, _, _, env = worker
            result = subprocess.run([*base, '--list-tests'], cwd=workspace, env=env,
                                    stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
            (output / f'{workspace.name}-discovery.log').write_text(result.stdout)
            if result.returncode:
                raise RuntimeError(f'PHPUnit discovery failed in {workspace.name}; inspect log')
            return discover(result.stdout)
        all_cases = list_cases(workers[0])
        total_expected = sum(all_cases.values())
        if args.expected_tests is not None and total_expected != args.expected_tests:
            raise RuntimeError(f'Canonical discovery found {sum(all_cases.values())}, expected {args.expected_tests}; refusing incomparable benchmark')
        measured = None
        if args.previous_evidence is not None:
            measured = measured_class_seconds(args.previous_evidence.resolve(strict=True), all_cases)
            print(f'Balancing {len(measured)} classes with capped previous JUnit timings (not acceptance evidence)', flush=True)
        groups = shard_cases(all_cases, args.jobs, workers[0][0], measured)
        expected = []
        union = Counter()
        for worker, group in zip(workers, groups):
            workspace, database, password, env = worker
            configure(workspace / 'phpunit.xml', database, password, group)
            cases = list_cases(worker)
            wanted = Counter({name: count for name, count in all_cases.items() if name.split('::', 1)[0] in group})
            if cases != wanted:
                raise RuntimeError(f'Shard discovery mismatch: {workspace.name}')
            observed_order = list(dict.fromkeys(name.split('::', 1)[0] for name in cases))
            if observed_order != group:
                raise RuntimeError(f'PHPUnit discovery did not preserve configured class order: {workspace.name}')
            expected.append(cases)
            union.update(cases)
            print(f'{workspace.name}: {len(group)} classes, {sum(cases.values())} tests', flush=True)
        if union != all_cases:
            raise RuntimeError('Shard discovery does not exactly cover the full suite')
        prep = time.monotonic() - started
        print(f'Preparation and discovery: {prep:.3f}s; starting parallel tests', flush=True)
        begin = time.monotonic()
        for workspace, _, _, env in workers:
            logfile = output / f'{workspace.name}.log'
            report = output / f'{workspace.name}.xml'
            with logfile.open('w') as log:
                process = subprocess.Popen([*base, '--order-by=default', '--fail-on-warning', '--fail-on-risky',
                                            '--fail-on-empty-test-suite', '--display-skipped',
                                            '--log-junit', str(report)], cwd=workspace, env=env,
                                           stdout=log, stderr=subprocess.STDOUT, start_new_session=True)
            processes.append((process, workspace.name, report, logfile))
        results = []
        remaining = set(range(len(processes)))
        while remaining:
            for i in sorted(remaining):
                process, name, report, logfile = processes[i]
                code = process.poll()
                if code is None:
                    continue
                remaining.remove(i)
                print(f'{name}: exit {code}; {logfile}', flush=True)
                if code == 0:
                    results.append(read_report(report, expected[i]))
            if remaining:
                time.sleep(0.2)
        elapsed = time.monotonic() - begin
        print(f'Test execution wall time: {elapsed:.3f}s; including preparation: {time.monotonic()-started:.3f}s', flush=True)
        if len(results) != args.jobs:
            raise RuntimeError('At least one shard failed; see private logs. Not qualified.')
        totals = tuple(map(sum, zip(*results)))
        print(f'Tests: {totals[0]}, assertions: {totals[1]}, skipped: {totals[2]}', flush=True)
        if totals[0] != total_expected or totals[2] != 1:
            raise RuntimeError('Unexpected final coverage or skip count')
        if source_revision(source) != revision:
            raise RuntimeError('Core source revision changed during Feature validation')
    finally:
        # Stop active process groups before dropping their isolated databases.
        for process, _, _, _ in processes:
            if process.poll() is None:
                os.killpg(process.pid, signal.SIGTERM)
        for process, _, _, _ in processes:
            if process.poll() is None:
                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    os.killpg(process.pid, signal.SIGKILL)
                    process.wait()
        failed_cleanup = []
        for sql in [*(f'DROP USER {account};' for account in reversed(accounts)),
                    *(f'DROP DATABASE `{database}`;' for database in reversed(databases))]:
            try:
                command(mysql, data=sql + '\n')
            except RuntimeError:
                failed_cleanup.append(sql)
        for workspace in workspaces:
            if workspace.exists():
                shutil.rmtree(workspace)
        if failed_cleanup:
            print('Cleanup failed; run these exact statements via sudo mysql on the local socket:', file=sys.stderr)
            print('\n'.join(failed_cleanup), file=sys.stderr)
            raise RuntimeError('Temporary database/account cleanup incomplete')
        print(f'Temporary database accounts and workspaces removed. Evidence: {output}', flush=True)
    print('Parallel Core Feature validation passed.', flush=True)


if __name__ == '__main__':
    def terminate(signum, frame):
        raise KeyboardInterrupt

    signal.signal(signal.SIGTERM, terminate)
    try:
        main()
    except KeyboardInterrupt:
        print('Feature validation interrupted.', file=sys.stderr)
        sys.exit(130)
    except (RuntimeError, OSError, subprocess.CalledProcessError, ET.ParseError) as error:
        print(f'FEATURE VALIDATION BLOCKED: {error}', file=sys.stderr)
        sys.exit(1)
