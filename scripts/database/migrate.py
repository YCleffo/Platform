"""Apply repository migrations to the identified local runtime databases."""

import argparse
import json
import subprocess
from collections.abc import Sequence
from pathlib import Path
from typing import TypedDict, cast
from urllib.parse import quote

ROOT = Path(__file__).resolve().parents[2]


class ContainerConfig(TypedDict):
    Labels: dict[str, str] | None


class ContainerInspection(TypedDict):
    Config: ContainerConfig


def command(args: Sequence[str], sql: str | None = None) -> str:
    result = subprocess.run(
        args,
        cwd=ROOT,
        input=sql,
        capture_output=True,
        text=True,
        encoding="utf-8",
        check=True,
    )
    return result.stdout


def container(service: str) -> str:
    value = command(["docker", "compose", "--profile", "control", "ps", "-q", service]).strip()
    if not value:
        raise RuntimeError("Required runtime service is not running: " + service)
    objects = cast(list[ContainerInspection], json.loads(command(["docker", "inspect", value])))
    labels = objects[0]["Config"]["Labels"] or {}
    if (
        labels.get("com.docker.compose.project") != "platform"
        or labels.get("com.docker.compose.service") != service
    ):
        raise RuntimeError("Unexpected runtime destination")
    return value


def sql(service: str, query: str) -> str:
    return command(
        [
            "docker",
            "exec",
            "-i",
            container(service),
            "sh",
            "-c",
            'exec psql -X -qAt -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"',
        ],
        query,
    )


def migrate(plane: str) -> None:
    service = "postgres" if plane == "core" else "control-postgres"
    expected_database = "platform" if plane == "core" else "platform_commercial"
    if sql(service, "SELECT current_database();").strip() != expected_database:
        raise RuntimeError("Database identity does not match runtime contract")
    database_config = json.loads(command(["docker", "inspect", container(service)]))[0]
    database_env = dict(
        item.split("=", 1) for item in database_config["Config"]["Env"] if "=" in item
    )
    if plane == "core":
        print(
            command(
                [
                    "docker",
                    "compose",
                    "--profile",
                    "control",
                    "run",
                    "--rm",
                    "--no-deps",
                    "-T",
                    "-e",
                    "DB_HOST=" + service,
                    "-e",
                    "DB_PORT=5432",
                    "-e",
                    "DB_NAME=" + expected_database,
                    "-e",
                    "DB_USER=" + database_env["POSTGRES_USER"],
                    "-e",
                    "DB_PASSWORD=" + database_env["POSTGRES_PASSWORD"],
                    "--entrypoint",
                    "php",
                    "backend",
                    "/app/bin/migrate-database.php",
                ]
            ).strip()
        )
    else:
        # Use the Commercial image with the database owner's credentials for this process.
        owner_url = (
            "postgresql://"
            + quote(database_env["POSTGRES_USER"], safe="")
            + ":"
            + quote(database_env["POSTGRES_PASSWORD"], safe="")
            + "@control-postgres:5432/"
            + quote(database_env["POSTGRES_DB"], safe="")
            + "?serverVersion=18&charset=utf8"
        )
        output = command(
            [
                "docker",
                "compose",
                "--profile",
                "control",
                "run",
                "--rm",
                "--no-deps",
                "-T",
                "-e",
                "CONTROL_DATABASE_URL=" + owner_url,
                "--entrypoint",
                "php",
                "control-plane",
                "bin/console",
                "doctrine:migrations:migrate",
                "--no-interaction",
            ]
        )
        print(output.strip())


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("plane", choices=["core", "commercial", "all"])
    args = parser.parse_args()
    try:
        for plane in ["core", "commercial"] if args.plane == "all" else [args.plane]:
            migrate(plane)
    except subprocess.CalledProcessError as error:
        raise SystemExit(
            "Migration failed; no credentials or SQL row diagnostics are printed. Exit "
            + str(error.returncode)
        ) from None
