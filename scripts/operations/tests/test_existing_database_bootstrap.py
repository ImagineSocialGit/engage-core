"""Run the owning bootstrap against an isolated command fixture, never MySQL."""
from pathlib import Path
import os
import shutil
import subprocess
import tempfile
import unittest

SCRIPTS = Path(__file__).resolve().parents[2]


class ExistingDatabaseBootstrapTest(unittest.TestCase):
    def run_fixture(self, *, selected='fixture-core', password='fixture-secret', probe=0, absent=False, extra=()):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            scripts = root / 'scripts'
            lib = scripts / 'operations/lib'
            lib.mkdir(parents=True)
            shutil.copy2(SCRIPTS / 'bootstrap-client-local.sh', scripts)
            shutil.copy2(SCRIPTS / 'operations/lib/launch_client_environment.py', lib)
            shutil.copy2(SCRIPTS / 'operations/lib/local_mysql_admin.sh', lib)
            (lib / 'client_file_permissions.py').write_text('pass\n')
            (root / 'bootstrap/cache').mkdir(parents=True)
            (root / 'bootstrap/app.php').touch()
            (root / 'artisan').touch()
            client = root / 'client/fixture-core'
            (client / 'config').mkdir(parents=True)
            (client / 'config/client.php').touch()
            (client / 'config/modules.php').touch()
            (root / '.env').write_text(f'APP_ENV=local\nCLIENT_KEY={selected}\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\n')
            (root / '.env').chmod(0o600)
            env = client / '.env'
            if not absent:
                env.write_text(f'DB_DATABASE=fixture_db\nDB_USERNAME=fixture_user\nDB_PASSWORD={password}\nROOT_DOMAIN=engagecore.test\nAPP_URL=http://engagecore.test\nCRM_APP_URL=http://crm.engagecore.test\n')
            if env.exists():
                env.chmod(0o600)
            before = env.read_bytes() if env.exists() else None
            commands = root / 'commands'
            commands.mkdir()
            log = root / 'calls'
            shims = {
                'id': 'exit 0',
                'sudo': '''if [[ "$1" == -u ]]; then shift 2; exec "$@"; fi
printf 'privileged provisioning\n' >> "$CALL_LOG"; exit 90''',
                'mysql': 'printf "mysql\\n" >> "$CALL_LOG"; exit 91',
                'openssl': 'printf "generate password\\n" >> "$CALL_LOG"; exit 92',
                'php': '''if [[ "$1" == -r ]]; then
  if [[ "$2" == *'SELECT DATABASE()'* ]]; then
    printf 'database proof\\n' >> "$CALL_LOG"; exit "$PROBE_EXIT"
  fi
  exit 1
fi
if [[ "$1" == *inspect-client-runtime.php ]]; then
  printf '%s\\n' __CLIENT_KEY__=fixture-core __ROOT_DOMAIN__=engagecore.test __APP_URL__=http://engagecore.test __CRM_APP_URL__=http://crm.engagecore.test __DB_DATABASE__=fixture_db __DB_USERNAME__=fixture_user
elif [[ "$1" == artisan && "$2" == env ]]; then
  printf 'The application environment is [local].\\n'
elif [[ "$1" == artisan && "$2" == engage:install ]]; then
  [[ "$*" == *--no-create-user* && "$*" != *--local-default-user* ]] || exit 93
  printf 'installation\\n' >> "$CALL_LOG"
fi''',
            }
            for name, body in shims.items():
                path = commands / name
                path.write_text('#!/usr/bin/env bash\n' + body + '\n')
                path.chmod(0o755)
            result = subprocess.run(['bash', str(scripts / 'bootstrap-client-local.sh'), 'fixture-core', '--existing-database', *extra],
                env={**os.environ, 'PATH': f'{commands}:{os.environ["PATH"]}', 'CALL_LOG': str(log), 'PROBE_EXIT': str(probe)},
                cwd=root, text=True, capture_output=True, timeout=90)
            return result, log.read_text().splitlines() if log.exists() else [], before, env.read_bytes() if env.exists() else None

    def test_existing_update_runs_install_after_database_proof_without_mysql_admin(self):
        result, calls, before, after = self.run_fixture()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(['database proof', 'installation'], calls)
        self.assertEqual(before, after)

    def test_missing_environment_or_credential_or_wrong_selection_never_provisions(self):
        for options in ({'absent': True}, {'password': ''}, {'selected': 'other-core'}, {'extra': ('--new-database',)}):
            with self.subTest(options=options):
                result, calls, before, after = self.run_fixture(**options)
                self.assertNotEqual(0, result.returncode)
                self.assertEqual([], calls)
                self.assertEqual(before, after)

    def test_failed_database_proof_never_installs_or_repairs(self):
        result, calls, before, after = self.run_fixture(probe=1)
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(['database proof'], calls)
        self.assertEqual(before, after)
