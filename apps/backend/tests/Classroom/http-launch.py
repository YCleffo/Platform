"""Start only the isolated classroom agent HTTP scenario; reuse local images.

python tests/Classroom/http-launch.py --source-container platform20-local-test-backend-test \
    --postgres-container platform20-local-test-postgres-test
Then run the Service Verification target with http and the printed fixturePath.
Teacher setup/control is CLI-only; the HTTP server exposes production agent
routes, credential middleware and actions. This is not the full app pipeline.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import tempfile
import time
from http.client import HTTPConnection
from pathlib import Path


def run(args: list[str]) -> str:
    result = subprocess.run(args, check=False, capture_output=True, text=True)
    if result.returncode != 0:
        raise RuntimeError(
            f"{args[0]} {args[1]} exited with {result.returncode}: {result.stderr.strip()}"
        )
    return result.stdout.strip()


def metadata(name: str) -> dict:
    return json.loads(run(["docker", "inspect", name]))[0]


def wait_for_server() -> None:
    for _ in range(40):
        connection = HTTPConnection("127.0.0.1", 19762, timeout=0.5)
        try:
            connection.request("GET", "/api/device-agent/commands")
            status = connection.getresponse().status
        except OSError:
            time.sleep(0.25)
        else:
            if status != 401:
                raise RuntimeError(
                    f"Classroom HTTP fixture returned unexpected status {status} before enrollment."
                )
            return
        finally:
            connection.close()
    raise RuntimeError("The classroom HTTP fixture never reached its authentication endpoint.")


def assert_disposable_project(service: dict, postgres: dict, env: dict, postgres_env: dict) -> None:
    service_labels = service["Config"]["Labels"] or {}
    postgres_labels = postgres["Config"]["Labels"] or {}
    project = service_labels.get("com.docker.compose.project")
    database = env.get("DB_NAME", "")
    if (
        not project
        or project == "platform"
        or postgres_labels.get("com.docker.compose.project") != project
        or service_labels.get("com.docker.compose.service") != "backend-test"
        or postgres_labels.get("com.docker.compose.service") != "postgres-test"
        or env.get("APP_ENV") != "test"
        or env.get("TEST_ISOLATED_RUNTIME") != "1"
        or env.get("DB_HOST") != "postgres-test"
        or not database.endswith("_test")
        or postgres_env.get("POSTGRES_DB") != database
        or not service["State"]["Running"]
        or not postgres["State"]["Running"]
    ):
        raise RuntimeError("Use a running disposable Compose backend-test and postgres-test pair.")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--runtime", type=Path)
    parser.add_argument("--backend-root", type=Path, default=Path(__file__).resolve().parents[2])
    parser.add_argument("--vendor-root", type=Path)
    parser.add_argument("--source-container", required=True)
    parser.add_argument("--postgres-container", required=True)
    parser.add_argument("--name", default="platform-classroom02-http")
    options = parser.parse_args()
    backend = options.backend_root.resolve()
    vendor = (options.vendor_root or backend / "vendor").resolve()
    if not (vendor / "autoload.php").is_file():
        raise RuntimeError("An installed Composer vendor tree is required; use --vendor-root.")
    service = metadata(options.source_container)
    env = dict(value.split("=", 1) for value in service["Config"]["Env"])
    postgres = metadata(options.postgres_container)
    postgres_env = dict(value.split("=", 1) for value in postgres["Config"]["Env"])
    assert_disposable_project(service, postgres, env, postgres_env)
    if env.get('S3_ENDPOINT_INTERNAL') != 'http://seaweedfs-test:8333' or not all(
        'test' in env.get(name, '') for name in ('S3_BUCKET_STORAGE', 'S3_BUCKET_EDUCATION')
    ):
        raise RuntimeError('The HTTP scenario requires the disposable S3 test service and buckets.')
    if re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,127}", options.name) is None:
        raise RuntimeError("Unsupported test container name.")

    runtime = (options.runtime or Path(tempfile.mkdtemp(prefix="classroom02-http-"))).resolve()
    if runtime.is_relative_to(backend) or runtime.is_relative_to(
        Path(__file__).resolve().parents[4]
    ):
        raise RuntimeError(
            "Place the temporary credential/runtime directory outside the repository."
        )
    runtime.mkdir(parents=True, exist_ok=True)
    if (runtime / "fixture.json").exists():
        raise RuntimeError(
            "Choose a fresh runtime directory; an existing fixture must be preserved."
        )
    postgres_user = postgres_env.get("POSTGRES_USER", "postgres")
    database_owner = env["DB_USER"]
    if re.fullmatch(r"[A-Za-z_][A-Za-z0-9_]*", database_owner) is None:
        raise RuntimeError("Unsupported test database owner identifier.")
    exists = run(
        [
            "docker",
            "exec",
            options.postgres_container,
            "psql",
            "-U",
            postgres_user,
            "-d",
            "postgres",
            "-tAc",
            "SELECT 1 FROM pg_database WHERE datname='classroom02_test'",
        ]
    )
    if exists != "1":
        run(
            [
                "docker",
                "exec",
                options.postgres_container,
                "psql",
                "-U",
                postgres_user,
                "-d",
                "postgres",
                "-v",
                "ON_ERROR_STOP=1",
                "-c",
                f'CREATE DATABASE classroom02_test OWNER "{database_owner}"',
            ]
        )
    env.update(
        {
            "DB_NAME": "classroom02_test",
            "CLASSROOM_HTTP_TEST": "1",
            "CLASSROOM_HTTP_CONTAINER": options.name,
            "CLASSROOM_HTTP_RUNTIME": "/classroom-runtime",
            "APP_ENV": "test",
            "APP_DEBUG": "false",
            "STORAGE_FILE_DIRECTORY": "/classroom-runtime/binaries",
            "CORE_SCHEDULER_ENABLED": "false",
            "CORE_EMAIL_WORKER_ENABLED": "false",
        }
    )
    # Browser fixtures are bound to platform_test and its nonce. This harness
    # uses a separate database and exposes only agent endpoints.
    env.pop("E2E_ISOLATION_PROOF", None)
    env = {
        key: value
        for key, value in env.items()
        if not key.startswith(("CORE_AUTH_BROWSER_", "CORE_PRIVACY_BROWSER_"))
    }
    env_file = runtime / "docker.env"
    networks = list(service["NetworkSettings"]["Networks"])
    if len(networks) != 1:
        raise RuntimeError("The source backend must have exactly one selected test network.")
    args = [
        "docker",
        "run",
        "--detach",
        "--pull=never",
        "--no-healthcheck",
        "--name",
        options.name,
        "--label",
        "io.platform.test.classroom-http=1",
        "--network",
        networks[0],
        "--publish",
        "127.0.0.1:19762:18762",
        "--env-file",
        str(env_file),
        "--workdir",
        "/classroom",
        "--mount",
        f"type=bind,source={runtime},target=/classroom-runtime",
        "--entrypoint",
        "sh",
        service["Config"]["Image"],
        "-ec",
        "while [ ! -f /classroom/.http-ready ]; do sleep 0.2; done; "
        "exec php -S 0.0.0.0:18762 /classroom/tests/Classroom/http-router.php",
    ]
    try:
        # Service credentials do not appear in stdout, command arguments or source files.
        env_file.write_text(
            "".join(
                key + "=" + value + "\n"
                for key, value in env.items()
                if "\n" not in value and "\r" not in value
            ),
            encoding="utf-8",
        )
        os.chmod(env_file, 0o600)
        container = run(args)
    finally:
        # Docker has copied the environment into the disposable container. Do not
        # retain an additional plaintext copy of backend credentials on the host.
        env_file.unlink(missing_ok=True)
    try:
        # Yii rebuilds request state and loads PHP classes for each HTTP request.
        # Stage the current source and dependencies once on the container filesystem
        # to avoid repeatedly reading them through a Docker Desktop bind mount.
        run(
            [
                "docker",
                "exec",
                "--user",
                "0",
                container,
                "mkdir",
                "-p",
                "/classroom/tests",
                "/classroom/runtime",
            ]
        )
        uid = run(["docker", "exec", container, "id", "-u"])
        gid = run(["docker", "exec", container, "id", "-g"])
        run(
            [
                "docker",
                "exec",
                "--user",
                "0",
                container,
                "chown",
                f"{uid}:{gid}",
                "/classroom/runtime",
            ]
        )
        for name in ("config", "src", "resources", "migrations", "composer.json", "composer.lock"):
            run(["docker", "cp", str(backend / name), f"{container}:/classroom/{name}"])
        run(["docker", "cp", str(vendor), f"{container}:/classroom/vendor"])
        run(
            [
                "docker",
                "cp",
                str(backend / "tests" / "Classroom"),
                f"{container}:/classroom/tests/Classroom",
            ]
        )
        result = json.loads(
            run(
                [
                    "docker",
                    "exec",
                    container,
                    "php",
                    "/classroom/tests/Classroom/http-fixture.php",
                    "init",
                ]
            )
        )
        run(["docker", "exec", "--user", "0", container, "touch", "/classroom/.http-ready"])
        wait_for_server()
    except Exception:
        subprocess.run(["docker", "stop", container], check=False, capture_output=True, text=True)
        raise
    print(
        json.dumps(
            {
                "container": options.name,
                "baseUrl": "http://127.0.0.1:19762",
                "fixturePath": str(runtime / "fixture.json"),
                "deviceId": result["deviceId"],
            }
        )
    )


if __name__ == "__main__":
    main()
