"""Credential resolution must match Compose, including quotes and percent-encoded URLs."""

import importlib.util
import io
import unittest
from contextlib import redirect_stderr
from pathlib import Path
from unittest.mock import call, patch

spec = importlib.util.spec_from_file_location(
    'roles', Path(__file__).with_name('provision-runtime-roles.py')
)
assert spec is not None and spec.loader is not None
roles = importlib.util.module_from_spec(spec)
spec.loader.exec_module(roles)


class ProvisionTargetsTest(unittest.TestCase):
    def test_only_selected_databases_are_provisioned(self):
        for argv, targets in (
            ([], ('core', 'commercial')),
            (['all'], ('core', 'commercial')),
            (['core'], ('core',)),
            (['commercial'], ('commercial',)),
        ):
            with (
                self.subTest(argv=argv),
                patch.object(roles.subprocess, 'run') as compose,
                patch.object(roles, 'provision') as provision,
            ):
                compose.return_value.returncode = 0
                compose.return_value.stdout = b'{"services": {}}'
                roles.main(argv)
                compose.assert_called_once()
                self.assertEqual('commercial' in targets, 'control' in compose.call_args.args[0])
                self.assertEqual(provision.call_args_list, [call(target, {}) for target in targets])

    def test_invalid_selection_stops_before_reading_compose_config(self):
        with patch.object(roles.subprocess, 'run') as compose, redirect_stderr(io.StringIO()):
            with self.assertRaises(SystemExit) as failure:
                roles.main(['unknown'])
            self.assertEqual(failure.exception.code, 2)
            compose.assert_not_called()


class ComposeCredentialsTest(unittest.TestCase):
    def test_core_uses_resolved_values_without_a_second_env_parser(self):
        services = {
            'backend': {
                'environment': {'DB_USER': 'shell_override', 'DB_PASSWORD': 'space # $ quote"'}
            },
            'backend-scheduler': {
                'environment': {'DB_USER': 'maintenance', 'DB_PASSWORD': "quoted'password"}
            },
        }
        self.assertEqual(
            ('shell_override', 'space # $ quote"', 'maintenance', "quoted'password"),
            roles.resolved_credentials(services, 'core'),
        )

    def test_commercial_decodes_uri_credentials_once(self):
        services = {
            name: {'environment': {'CONTROL_DATABASE_URL': url}}
            for name, url in (
                ('control-plane', 'postgresql://runtime:quote%27%40%25@db/platform_commercial'),
                ('control-scheduler', 'postgresql://scheduler:space%20%23@db/platform_commercial'),
            )
        }
        self.assertEqual(
            ('runtime', "quote'@%", 'scheduler', 'space #'),
            roles.resolved_credentials(services, 'commercial'),
        )

    def test_missing_password_fails_closed(self):
        with self.assertRaises(RuntimeError):
            roles.resolved_credentials(
                {
                    'control-plane': {
                        'environment': {'CONTROL_DATABASE_URL': 'postgresql://owner@db/test'}
                    }
                },
                'commercial',
            )


if __name__ == '__main__':
    unittest.main()
