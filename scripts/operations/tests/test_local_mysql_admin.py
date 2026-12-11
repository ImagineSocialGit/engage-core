"""Exercise the shell's administrator selection without touching MySQL or sudo."""
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

HELPER = Path(__file__).resolve().parents[1] / 'lib/local_mysql_admin.sh'


class LocalMysqlAdminTest(unittest.TestCase):
    def exercise(self, *, socket_available=True, ddl_exit=0, sudo_exit=0):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            sudo = root / 'sudo'
            log = root / 'calls'
            sudo.write_text('''#!/usr/bin/env bash
printf '%s\\n' "$*" >> "$CALL_LOG"
if [[ "$1" == -v ]]; then exit "$SUDO_EXIT"; fi
if [[ "$*" == *'SELECT 1' ]]; then exit "$PROBE_EXIT"; fi
if [[ "$*" == *'ownership probe' ]]; then printf '0\\n'; exit 0; fi
cat >/dev/null
exit "$DDL_EXIT"
''')
            sudo.chmod(0o755)
            result = subprocess.run(['bash', '-c', '''set -Eeuo pipefail
source "$1"
select_local_mysql_admin
local_mysql_admin -e 'ownership probe'
local_mysql_admin --batch --skip-force <<'SQL'
CREATE DATABASE test_fixture;
SQL
''', 'mysql-fixture', str(HELPER)],
                env={**os.environ, 'PATH': f'{root}:{os.environ["PATH"]}',
                     'CALL_LOG': str(log), 'PROBE_EXIT': '0' if socket_available else '1',
                     'SUDO_EXIT': str(sudo_exit), 'DDL_EXIT': str(ddl_exit)},
                capture_output=True, text=True, timeout=5)
            return result, log.read_text().splitlines()

    def test_socket_authorization_avoids_password_prompts_for_both_operations(self):
        result, calls = self.exercise()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(len(calls), 4)
        self.assertEqual(calls[0], '-v')
        for call in calls[1:]:
            self.assertIn('--protocol=socket', call.split())
            self.assertIn('--skip-password', call.split())
            self.assertNotIn('-p', call.split())

    def test_password_fallback_is_selected_before_ddl_and_does_not_retry_failed_ddl(self):
        result, calls = self.exercise(socket_available=False, ddl_exit=17)
        self.assertEqual(result.returncode, 17)
        self.assertEqual(len(calls), 4)
        self.assertIn('--skip-password', calls[1].split())
        for call in calls[2:]:
            self.assertIn('-p', call.split())
            self.assertNotIn('--skip-password', call.split())
        self.assertIn('administrator password required', result.stderr)

    def test_denied_workstation_authorization_never_attempts_mysql(self):
        result, calls = self.exercise(sudo_exit=1)
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(calls, ['-v'])
