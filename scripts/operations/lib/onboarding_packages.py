#!/usr/bin/env python3
"""Source-only Core package composition; no active client, vendor or DB writes.

Package owners supply engage-package.json and Composer metadata. Catalog discovery
is local; selected source creation additionally proves the published main refs and
Composer's exact locked package references before publishing a client repository.
"""
from __future__ import annotations

import argparse
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile
import shutil

import package_workflow as workflow
from creation_environment import require_local_creation, CreationEnvironmentError

ROOT = Path(__file__).resolve().parents[3]
SHA = re.compile(r'[a-f0-9]{40}\Z')
MAX_JSON = 2 * 1024 * 1024


class OnboardingBlocked(RuntimeError):
    pass


def require(ok, code):
    if not ok:
        raise OnboardingBlocked(code)


def read_json(path, maximum=MAX_JSON):
    info = path.lstat()
    require(stat.S_ISREG(info.st_mode) and 0 < info.st_size <= maximum,
            'onboarding_json_unsafe')
    data = json.loads(path.read_text(encoding='utf-8'))
    require(type(data) is dict, 'onboarding_json_invalid')
    return data


def environment():
    allowed = ('HOME', 'PATH', 'SSH_AUTH_SOCK', 'COMPOSER_HOME', 'XDG_CONFIG_HOME',
               'XDG_CACHE_HOME', 'LANG', 'LC_ALL')
    return {**{key: os.environ[key] for key in allowed if key in os.environ},
            'GIT_TERMINAL_PROMPT': '0', 'GIT_NO_REPLACE_OBJECTS': '1',
            'COMPOSER_NO_INTERACTION': '1'}


def command(argv, cwd, *, timeout=30):
    try:
        result = subprocess.run(argv, cwd=cwd, env=environment(),
                                stdin=subprocess.DEVNULL, capture_output=True,
                                timeout=timeout, check=False,
                                umask=0o022 if argv[0] == "composer" else -1)
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise OnboardingBlocked('onboarding_command_unavailable') from exc
    require(result.returncode == 0 and len(result.stdout) <= MAX_JSON,
            'onboarding_command_failed')
    return result.stdout.decode('utf-8').strip()


def inspect_package(path, owner):
    require(path.is_dir() and not path.is_symlink(), 'onboarding_package_path_unsafe')
    descriptor = read_json(path / 'engage-package.json')
    composer = read_json(path / 'composer.json')
    require(descriptor.get('platform', 'core') == 'core', 'onboarding_package_platform_unsupported')
    require(workflow.validated_descriptor(path) == descriptor,
            'onboarding_package_descriptor_changed')
    require(descriptor['github_owner'] == owner, 'onboarding_package_owner_mismatch')
    expected_origin = f'git@github.com:{owner}/{path.name}.git'
    require(command(['git', 'rev-parse', '--show-toplevel'], path) == str(path.resolve())
            and command(['git', 'symbolic-ref', '--short', 'HEAD'], path) == 'main'
            and command(['git', 'config', '--local', '--get', 'remote.origin.url'], path) == expected_origin,
            'onboarding_package_repository_mismatch')
    commit = command(['git', 'rev-parse', 'HEAD'], path)
    require(SHA.fullmatch(commit) and not command(['git', 'status', '--porcelain',
                '--untracked-files=normal'], path), 'onboarding_package_source_dirty')
    for name in ('engage-package.json', 'composer.json'):
        require(command(['git', 'ls-files', '--error-unmatch', '--', name], path) == name,
                'onboarding_package_metadata_untracked')
    dependencies = composer.get('require', {})
    require(type(dependencies) is dict and all(type(k) is str and type(v) is str
            for k, v in dependencies.items()), 'onboarding_package_dependencies_invalid')
    private = sorted(name for name in dependencies if name.startswith(workflow.PACKAGE_PREFIX))
    require(all(workflow.NAME_PATTERN.fullmatch(name.removeprefix(workflow.PACKAGE_PREFIX))
                for name in private), 'onboarding_package_dependencies_invalid')
    return (dict(name=descriptor['name'], kind=descriptor['kind'], commit=commit,
                 module_keys=sorted(row['module_key'] for row in workflow.package_modules(descriptor)),
                 requires=private), descriptor)


def discover(root, owner):
    """A catalog is discovery, not proof that every local branch is published."""
    require(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9-]*', owner), 'onboarding_owner_invalid')
    rows, unavailable = [], []
    for path in sorted(root.parent.iterdir()):
        if path == root or not workflow.NAME_PATTERN.fullmatch(path.name):
            continue
        descriptor_path = path / 'engage-package.json'
        if not descriptor_path.exists() and not descriptor_path.is_symlink():
            continue  # No package-owner declaration; never infer module metadata.
        try:
            require(not path.is_symlink(), 'onboarding_package_path_unsafe')
            if read_json(descriptor_path).get('platform', 'core') != 'core':
                continue
            row, _ = inspect_package(path, owner)
            rows.append(row)
        except (OnboardingBlocked, workflow.WorkflowError, OSError, ValueError, KeyError, TypeError, AttributeError):
            unavailable.append(path.name)
    return dict(schema=1, platform='core', packages=rows, unavailable=unavailable)


def selection(raw):
    require(type(raw) is dict and set(raw) == {'schema', 'packages', 'modules'}
            and type(raw['schema']) is int and raw['schema'] == 1
            and type(raw['packages']) is list and 0 < len(raw['packages']) <= 128
            and type(raw['modules']) is list and len(raw['modules']) <= 256,
            'onboarding_selection_invalid')
    pins = {}
    for row in raw['packages']:
        require(type(row) is dict and set(row) == {'name', 'commit'}
                and type(row['name']) is str and row['name'].startswith(workflow.PACKAGE_PREFIX)
                and workflow.NAME_PATTERN.fullmatch(row['name'].removeprefix(workflow.PACKAGE_PREFIX))
                and type(row['commit']) is str and SHA.fullmatch(row['commit'])
                and row['name'] not in pins, 'onboarding_selection_invalid')
        pins[row['name']] = row['commit']
    modules = raw['modules']
    require(all(type(key) is str and workflow.MODULE_PATTERN.fullmatch(key) for key in modules)
            and len(set(modules)) == len(modules), 'onboarding_selection_invalid')
    return pins, modules


def builtin_keys(root):
    raw = json.loads(command(['php', str(root / 'scripts/list-onboarding-modules.php')], root))
    require(type(raw) is dict and raw.get('schema') == 1 and type(raw.get('modules')) is list,
            'onboarding_builtin_catalog_invalid')
    keys = [row['key'] for row in raw['modules']]
    require(keys and all(type(key) is str and workflow.MODULE_PATTERN.fullmatch(key) for key in keys)
            and len(set(keys)) == len(keys), 'onboarding_builtin_catalog_invalid')
    return set(keys)


def plan(root, owner, raw):
    pins, enabled = selection(raw)
    descriptors = []
    module_keys = set()
    paths = {}
    for name, commit in sorted(pins.items()):
        path = root.parent / name.removeprefix(workflow.PACKAGE_PREFIX)
        row, descriptor = inspect_package(path, owner)
        require(row['name'] == name and row['commit'] == commit,
                'onboarding_package_revision_changed')
        require(set(row['requires']) <= pins.keys(), 'onboarding_package_dependency_missing')
        module_keys.update(row['module_keys'])
        descriptors.append(descriptor)
        paths[name] = path
    require(not module_keys & builtin_keys(root), 'onboarding_package_module_collision')
    require(set(enabled) <= module_keys, 'onboarding_external_module_unavailable')
    registry = dict(schema=1, packages=descriptors)
    # Existing package workflow owns the descriptor and registry rendering rules.
    workflow.validate_registry(registry)
    return pins, enabled, registry, paths


def verify_published(owner, pins, paths):
    for name, commit in pins.items():
        path = paths[name]
        remote = f'git@github.com:{owner}/{path.name}.git'
        require(command(['git', 'ls-remote', '--exit-code', '--heads', remote,
                        'refs/heads/main'], path, timeout=60) == commit + '\trefs/heads/main',
                'onboarding_package_not_published')


def verify_lock(lock, owner, pins):
    rows = lock.get('packages')
    require(type(rows) is list and not lock.get('packages-dev'), 'onboarding_lock_invalid')
    actual = {}
    for row in rows:
        require(type(row) is dict and type(row.get('name')) is str, 'onboarding_lock_invalid')
        name = row['name']
        require(name != 'laravel/framework' and not name.startswith('illuminate/'),
                'onboarding_lock_framework_shadow')
        if not name.startswith(workflow.PACKAGE_PREFIX):
            continue
        require(name in pins and name not in actual, 'onboarding_lock_unreviewed_package')
        slug = name.removeprefix(workflow.PACKAGE_PREFIX)
        source = row.get('source')
        require(type(source) is dict and source.get('type') == 'git'
                and source.get('reference') == pins[name]
                and source.get('url') in (f'git@github.com:{owner}/{slug}.git',
                                          f'https://github.com/{owner}/{slug}.git'),
                'onboarding_lock_revision_changed')
        actual[name] = source['reference']
    require(actual == pins, 'onboarding_lock_package_missing')


def compose(root, owner, scaffold, client, raw, *, dry_run=False):
    require(workflow.CLIENT_PATTERN.fullmatch(client) and scaffold.parent == root / 'client'
            and scaffold.name.startswith('.' + client + '.creating.')
            and scaffold.is_dir() and not scaffold.is_symlink()
            and scaffold == scaffold.resolve() and scaffold.stat().st_uid == os.geteuid()
            and not (scaffold / '.git').exists() and not (scaffold / '.git').is_symlink()
            and (scaffold / 'config').is_dir() and not (scaffold / 'config').is_symlink(),
            'onboarding_scaffold_unsafe')
    pins, enabled, registry, paths = plan(root, owner, raw)
    files = ('composer.json', 'composer.lock', '.gitignore', 'config/modules.php',
             'config/' + workflow.REGISTRY_NAME, 'config/client_packages.php')
    for relative in files:
        path = scaffold / relative
        if relative in ('.gitignore', 'config/modules.php'):
            require(stat.S_ISREG(path.lstat().st_mode), 'onboarding_scaffold_unsafe')
        else:
            require(not path.exists() and not path.is_symlink(), 'onboarding_scaffold_package_conflict')
    require(not (scaffold / '.env').exists() and not (scaffold / '.env').is_symlink()
            and not (scaffold / 'vendor').exists() and not (scaffold / 'vendor').is_symlink(),
            'onboarding_scaffold_unsafe')
    selected = json.loads(command(['php', '-r', 'echo json_encode((require $argv[1])["enabled"]);',
                                  str(scaffold / 'config/modules.php')], root))
    require(type(selected) is list and all(type(key) is str and workflow.MODULE_PATTERN.fullmatch(key)
            for key in selected) and not set(selected) & set(enabled), 'onboarding_scaffold_modules_invalid')
    if dry_run:
        return dict(packages=sorted(pins), modules=enabled, lock_verified=False)
    verify_published(owner, pins, paths)
    composer = None
    for descriptor in registry['packages']:
        composer = workflow.compose_client_composer(composer, {**descriptor, '_client_key': client})
    (scaffold / 'composer.json').write_text(workflow.pretty_json(composer))
    (scaffold / 'config' / workflow.REGISTRY_NAME).write_text(workflow.pretty_json(registry))
    (scaffold / 'config/client_packages.php').write_text(workflow.manifest_php(registry))
    ignore = scaffold / '.gitignore'
    if '/vendor/' not in ignore.read_text().splitlines():
        with ignore.open('a') as stream:
            stream.write('\n/vendor/\n')
    if enabled:
        lines = ['<?php', '', 'return [', "    'enabled' => ["]
        lines.extend('        ' + workflow.php_literal(key) + ',' for key in selected + enabled)
        (scaffold / 'config/modules.php').write_text('\n'.join(lines + ['    ],', '];', '']))
    command(['composer', 'update', '--no-install', '--no-scripts', '--no-plugins',
             '--no-interaction', '--no-progress'], scaffold, timeout=600)
    command(['composer', 'validate', '--no-check-publish', '--no-interaction', '--no-plugins'], scaffold, timeout=60)
    verify_lock(read_json(scaffold / 'composer.lock'), owner, pins)
    require(not (scaffold / 'vendor').exists() and not (scaffold / 'vendor').is_symlink(),
            'onboarding_scaffold_vendor_created')
    # Confirm the same declarations and published refs survived Composer resolution.
    require(plan(root, owner, raw) == (pins, enabled, registry, paths), 'onboarding_package_source_changed')
    verify_published(owner, pins, paths)
    return dict(packages=sorted(pins), modules=enabled, lock_verified=True)


def install_fresh(root, owner, client):
    """Materialize an already reviewed managed lock before local DB provisioning.

    Only the fresh path calls this. Existing vendor trees (including links) are
    never replaced. The source creator's canonical managed composer shape is
    required; custom manifests continue to use the existing package workflow.
    """
    require(workflow.CLIENT_PATTERN.fullmatch(client), 'onboarding_client_invalid')
    directory = root / 'client' / client
    require(directory.is_dir() and directory == directory.resolve()
            and directory.stat().st_uid == os.geteuid()
            and not (directory / '.env').exists() and not (directory / '.env').is_symlink(),
            'onboarding_fresh_client_required')
    vendor = directory / 'vendor'
    require(not vendor.exists() and not vendor.is_symlink(), 'onboarding_vendor_already_exists')
    manifest, lock_path = directory / 'composer.json', directory / 'composer.lock'
    # The canonical registry/manifest must be regular source files, not links.
    read_json(directory / 'config' / workflow.REGISTRY_NAME)
    require(stat.S_ISREG((directory / 'config/client_packages.php').lstat().st_mode),
            'onboarding_managed_registry_required')
    registry, managed = workflow.safe_registry(directory)
    require(managed and registry['packages'], 'onboarding_managed_registry_required')
    canonical = None
    for descriptor in registry['packages']:
        require(descriptor.get('platform', 'core') == 'core' and descriptor.get('github_owner') == owner,
                'onboarding_package_owner_mismatch')
        canonical = workflow.compose_client_composer(canonical, {**descriptor, '_client_key': client})
    require(read_json(manifest) == canonical, 'onboarding_managed_composer_changed')
    lock = read_json(lock_path)
    require(type(lock.get('packages')) is list and all(type(row) is dict for row in lock['packages']),
            'onboarding_lock_invalid')
    names = {row['name'] for row in registry['packages']}
    pins = {}
    for row in lock.get('packages', []):
        if row.get('name') in names:
            ref = (row.get('source') or {}).get('reference')
            require(type(ref) is str and SHA.fullmatch(ref), 'onboarding_lock_invalid')
            pins[row['name']] = ref
    require(set(pins) == names, 'onboarding_lock_package_missing')
    verify_lock(lock, owner, pins)
    before = (manifest.read_bytes(), lock_path.read_bytes(),
              (directory / 'config' / workflow.REGISTRY_NAME).read_bytes(),
              (directory / 'config/client_packages.php').read_bytes())
    require(command(['git', 'rev-parse', '--show-toplevel'], directory) == str(directory)
            and not command(['git', 'status', '--porcelain', '--untracked-files=normal'], directory),
            'onboarding_client_source_dirty')
    # Generate in a private sibling temp folder. No source or preexisting vendor
    # is rewritten; failed Composer installation cannot leave a partial vendor.
    with tempfile.TemporaryDirectory(prefix='.' + client + '.packages.', dir=directory.parent) as temp:
        scratch = Path(temp)
        shutil.copyfile(manifest, scratch / 'composer.json')
        shutil.copyfile(lock_path, scratch / 'composer.lock')
        command(['composer', 'validate', '--no-check-publish', '--no-interaction', '--no-plugins'], scratch, timeout=60)
        command(['composer', 'install', '--no-dev', '--no-scripts', '--no-plugins',
                 '--no-interaction', '--no-progress', '--prefer-dist'], scratch, timeout=900)
        require((scratch / 'composer.json').read_bytes() == before[0]
                and (scratch / 'composer.lock').read_bytes() == before[1], 'onboarding_lock_changed')
        installed = read_json(scratch / 'vendor/composer/installed.json')
        verify_lock(installed, owner, pins)
        require(stat.S_ISREG((scratch / 'vendor/autoload.php').lstat().st_mode)
                and not (scratch / 'vendor').is_symlink(), 'onboarding_autoloader_missing')
        require(not vendor.exists() and not vendor.is_symlink()
                and (manifest.read_bytes(), lock_path.read_bytes(),
                     (directory / 'config' / workflow.REGISTRY_NAME).read_bytes(),
                     (directory / 'config/client_packages.php').read_bytes()) == before
                and not command(['git', 'status', '--porcelain', '--untracked-files=normal'], directory),
                'onboarding_client_source_changed')
        # The parent temporary directory is private, but the vendor root must
        # be traversable by the authorized web group after moving it.
        os.rename(scratch / 'vendor', vendor)
    return dict(packages=sorted(pins), lock_verified=True, vendor_installed=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--owner', default='ImagineSocialGit')
    modes = parser.add_subparsers(dest='mode', required=True)
    modes.add_parser('catalog')
    reviewer = modes.add_parser('review')
    reviewer.add_argument('--selection', type=Path, required=True)
    installer = modes.add_parser('install-fresh')
    installer.add_argument('--client', required=True)
    composer = modes.add_parser('compose')
    composer.add_argument('--selection', type=Path, required=True)
    composer.add_argument('--scaffold', type=Path, required=True)
    composer.add_argument('--client', required=True)
    composer.add_argument('--dry-run', action='store_true')
    args = parser.parse_args()
    try:
        require(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9-]*', args.owner), 'onboarding_owner_invalid')
        if args.mode == 'catalog':
            result = discover(ROOT, args.owner)
        elif args.mode == 'review':
            pins, enabled, _, paths = plan(ROOT, args.owner, read_json(args.selection))
            verify_published(args.owner, pins, paths)
            result = dict(packages=sorted(pins), modules=enabled)
        elif args.mode == 'install-fresh':
            require_local_creation(ROOT, 'Fresh locked package installation')
            result = install_fresh(ROOT, args.owner, args.client)
        else:
            if not args.dry_run:
                require_local_creation(ROOT, 'Onboarding package composition')
            result = compose(ROOT, args.owner, args.scaffold, args.client, read_json(args.selection),
                             dry_run=args.dry_run)
        print(json.dumps(result, sort_keys=True))
        return 0
    except (OnboardingBlocked, workflow.WorkflowError, CreationEnvironmentError, OSError, ValueError, KeyError, TypeError, AttributeError) as exc:
        code = str(exc) if isinstance(exc, OnboardingBlocked) else 'onboarding_package_contract_invalid'
        print(code, file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
