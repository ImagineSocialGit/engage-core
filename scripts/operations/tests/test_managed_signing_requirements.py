"""The legacy launcher cannot act as an alternate managed credential writer."""
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest import mock

spec = importlib.util.spec_from_file_location(
    "launch_client_environment",
    Path(__file__).resolve().parents[1] / "lib/launch_client_environment.py",
)
launcher = importlib.util.module_from_spec(spec)
spec.loader.exec_module(launcher)


class ManagedSigningRequirementsTest(unittest.TestCase):
    def test_legacy_paths_block_before_prompts_or_writes_for_pending_or_invalid_keys(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            plan, root_env, client_env, state = [root / name for name in ("plan.json", "root.env", "client.env", "state.json")]
            root_env.write_text("APP_ENV=local\n")
            client_env.write_text("ROOT_DOMAIN=example.test\n")
            before = (root_env.read_bytes(), client_env.read_bytes())
            ordinary = {"key": "APP_KEY", "status": "missing", "requirement": "required", "secret": True}
            for status in ("missing", "unresolved", "invalid", "mismatch"):
                with self.subTest(status=status):
                    managed = {"key": "CALLER_SECRET", "status": status, "requirement": "required",
                               "scope": "client", "secret": True, "provisioned_after_installation": True}
                    plan.write_text(json.dumps({"environment_requirements": [ordinary, managed],
                                                "setup_steps": [{"key": "test", "environment_keys": ["CALLER_SECRET"]}]}))
                    with mock.patch.object(launcher.getpass, "getpass") as secret_prompt, \
                         mock.patch("builtins.input") as prompt:
                        for action in (lambda: launcher.resolve_requirements(plan, root_env, client_env, "all"),
                                       lambda: launcher.run_setup_steps(plan, root_env, client_env, state),
                                       lambda: launcher.prompt_value(managed, None)):
                            with self.assertRaises(SystemExit):
                                action()
                        prompt.assert_not_called()
                        secret_prompt.assert_not_called()
                    self.assertEqual(before, (root_env.read_bytes(), client_env.read_bytes()))
                    self.assertFalse(state.exists())

    def test_ready_managed_key_does_not_block_ordinary_requirement_processing(self):
        launcher.reject_managed_credential_blockers({"environment_requirements": [
            {"key": "CALLER_SECRET", "requirement": "required", "status": "ready", "provisioned_after_installation": True},
            {"key": "APP_KEY", "requirement": "required", "status": "missing"},
        ]})
