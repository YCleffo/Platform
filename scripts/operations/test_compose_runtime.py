"""Check resolved runtime settings without starting services or loading a local .env."""

import json
import os
import re
import subprocess
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

ROOT = Path(__file__).resolve().parents[2]
SETTINGS = dict(
    re.findall(
        r"^((?:MEDIA_|AUTH_PASSKEY_)[A-Z_]+)=(true|false|[0-9]+)$",
        (ROOT / ".env.example").read_text(encoding="utf-8"),
        re.MULTILINE,
    )
)


def environments(
    overrides: dict[str, str], overlay: str | None = None
) -> dict[str, dict[str, str]]:
    files = ["compose.yaml", *([overlay] if overlay else [])]
    required = {
        key: "synthetic-" + key.lower()
        for file in files
        for key in re.findall(r"\$\{([A-Z0-9_]+):\?", (ROOT / file).read_text(encoding="utf-8"))
    }
    values = {**required, "POSTGRES_DB": "platform_test", "POSTGRES_USER": "test", **overrides}
    env = {
        key: os.environ[key]
        for key in ("PATH", "SystemRoot", "ProgramFiles", "TEMP", "TMP")
        if key in os.environ
    }
    with TemporaryDirectory(prefix="platform-compose-test-") as directory:
        env["DOCKER_CONFIG"] = directory
        synthetic = Path(directory) / "settings.env"
        synthetic.write_text("".join(f"{key}={value}\n" for key, value in values.items()))
        command = ["docker", "compose", "--env-file", str(synthetic)]
        command.extend(["--project-name", "platform-test-compose-settings"])
        for file in files:
            command.extend(["-f", file])
        result = subprocess.run(
            [*command, "--profile", "*", "config", "--format", "json"],
            env=env,
            cwd=ROOT,
            capture_output=True,
            check=True,
        )
    services = json.loads(result.stdout)["services"]
    return {name: service.get("environment", {}) for name, service in services.items()}


class RuntimeComposeTest(unittest.TestCase):
    def assert_runtime(self, services: dict[str, dict[str, str]], settings: dict[str, str]) -> None:
        for key, expected in settings.items():
            service = "backend-scheduler" if key.startswith("MEDIA_CLEANUP_") else "backend"
            self.assertEqual(expected, services[service][key], key)
            if service == "backend" and key.startswith("MEDIA_"):
                self.assertEqual(expected, services["backend-media-worker"][key], key)

    def test_local_defaults_match_the_example(self) -> None:
        self.assertEqual("false", SETTINGS["MEDIA_WORKER_REQUIRED"])
        self.assertEqual("true", SETTINGS["MEDIA_WORKER_ENABLED"])
        self.assert_runtime(environments({}), SETTINGS)

    def test_the_example_describes_standalone_core(self) -> None:
        example = dict(
            re.findall(
                r"^((?:PLATFORM|CONTROL_PLANE)_[A-Z_]+)=(.*)$",
                (ROOT / ".env.example").read_text(encoding="utf-8"),
                re.MULTILINE,
            )
        )
        services = environments(example)
        for service in ("backend", "backend-scheduler", "backend-realtime"):
            for key in (
                "PLATFORM_INSTALLATION_ID",
                "PLATFORM_DEPLOYMENT_MODE",
                "CONTROL_PLANE_URL",
                "CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF",
            ):
                self.assertEqual("", example[key], key)
                self.assertEqual("", services[service][key], f"{service}: {key}")

    def test_local_readiness_can_require_the_enabled_worker(self) -> None:
        self.assert_runtime(
            environments({"MEDIA_WORKER_REQUIRED": "true"}),
            {"MEDIA_WORKER_REQUIRED": "true", "MEDIA_WORKER_ENABLED": "true"},
        )

    def test_explicit_settings_reach_their_owners_only_in_runtime(self) -> None:
        overrides = {
            key: str(int(value) + 1) if value.isdigit() else "false"
            for key, value in SETTINGS.items()
        }
        services = environments(overrides, "compose.ci.yaml")
        self.assert_runtime(services, overrides)
        for isolated in ("backend-test", "backend-production-smoke", "control-plane-test"):
            self.assertFalse(overrides.keys() & services[isolated].keys(), isolated)

    def test_production_requires_the_worker_even_with_local_overrides(self) -> None:
        services = environments(
            {"MEDIA_WORKER_ENABLED": "false", "MEDIA_WORKER_REQUIRED": "false"},
            "compose.prod.yaml",
        )
        self.assert_runtime(
            services,
            {"MEDIA_WORKER_ENABLED": "true", "MEDIA_WORKER_REQUIRED": "true"},
        )


if __name__ == "__main__":
    unittest.main()
