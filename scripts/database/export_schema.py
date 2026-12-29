"""Export DBML from a migrated PostgreSQL catalog, or verify saved DBML.

Uses psql (local or in Compose); reads schema metadata only. Python stdlib only.
JSON retains checks, partial/expression indexes, triggers and functions which a
DBML diagram cannot fully express. Never infer a foreign key from a column name.
"""

import argparse
import hashlib
import json
import re
import subprocess
import sys
from collections.abc import Callable, Sequence
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT))

from scripts.database.catalog_types import (  # noqa: E402 - direct script execution needs ROOT
    Catalog,
    ColumnDefinition,
    MigrationSource,
    decode_catalog,
    decode_migration_history,
)

TARGETS = {
    "core": ("core", "docs/database/core/Core_v2.dbml"),
    "runtime": ("platform_runtime", "docs/database/runtime/Platform_Runtime_v1.dbml"),
    "commercial": (
        "commercial",
        "docs/database/commercial/Commercial_ControlPlane_v2.dbml",
    ),
    "education": ("education", "docs/database/education/Education_v1.dbml"),
    "device_management": (
        "device_management",
        "docs/database/device_management/DeviceManagement_v1.dbml",
    ),
    "storage": ("storage", "docs/database/storage/Storage_v1.dbml"),
    "media": ("media", "docs/database/media/Media_v1.dbml"),
    "chat": ("chat", "docs/database/chat/Chat_v1.dbml"),
    "realtime": ("realtime", "docs/database/realtime/Realtime_v1.dbml"),
    "notifications": ("notifications", "docs/database/notifications/Notifications_v1.dbml"),
    "activity": ("activity", "docs/database/activity/Activity_v1.dbml"),
    "workspace": ("workspace", "docs/database/workspace/Workspace_v1.dbml"),
}

COMMENT_TRANSLATIONS: dict[str, str] = json.loads(
    (ROOT / "docs/database/comment-translations.ru.json").read_text(encoding="utf-8")
)

PLANE_SCHEMAS = {
    "core": {"core", "platform_runtime", "public"},
    "commercial": {"commercial", "public"},
    "education": {"education"},
    "device_management": {"device_management"},
    "storage": {"storage", "media"},
    "chat": {"chat"},
    "realtime": {"realtime"},
    "notifications": {"notifications"},
    "activity": {"activity"},
    "workspace": {"workspace"},
}

SNAPSHOTS = {
    "core": "docs/database/core/schema.catalog.json",
    "commercial": "docs/database/commercial/schema.catalog.json",
    "education": "docs/database/education/schema.catalog.json",
    "device_management": "docs/database/device_management/schema.catalog.json",
    "storage": "docs/database/storage/schema.catalog.json",
    "activity": "docs/database/activity/schema.catalog.json",
    "chat": "docs/database/chat/schema.catalog.json",
    "realtime": "docs/database/realtime/schema.catalog.json",
    "notifications": "docs/database/notifications/schema.catalog.json",
    "workspace": "docs/database/workspace/schema.catalog.json",
}

PLANE_TARGETS = {
    "core": ["core", "runtime"],
    "commercial": ["commercial"],
    "education": ["education"],
    "device_management": ["device_management"],
    "storage": ["storage", "media"],
    "chat": ["chat"],
    "realtime": ["realtime"],
    "notifications": ["notifications"],
    "activity": ["activity"],
    "workspace": ["workspace"],
}


def quote(value: object) -> str:
    return (
        "'"
        + str(value)
        .replace("\\", "\\\\")
        .replace("'", "\\'")
        .replace("\r", "")
        .replace("\n", "\\n")
        + "'"
    )


def identifier(value: str) -> str:
    return (
        value
        if re.fullmatch(r"[A-Za-z_][A-Za-z_0-9]*", value)
        else '"' + value.replace('"', '\\"') + '"'
    )


def fields(values: Sequence[str]) -> str:
    result = ", ".join(identifier(v) for v in values)
    return "(" + result + ")" if len(values) > 1 else result


def bilingual_comment(original: str) -> str:
    return COMMENT_TRANSLATIONS[original] + " / " + original


def generated_value(table: str, column: ColumnDefinition) -> str:
    mode = {"s": "STORED", "v": "VIRTUAL"}.get(column["generated"])
    expression = column.get("generated_expression")
    if not mode or not expression or column["default"] is not None:
        raise ValueError(f"Invalid generated column {table}.{column['name']}")
    return f"GENERATED ALWAYS AS ({expression}) {mode}"


def render(catalog: Catalog, schema: str, *, combined: bool = False) -> str:
    included = set(catalog["schemas"]) if combined else {schema}
    if schema in ("core", "commercial"):
        included.add("public")
    tables = [t for t in catalog["tables"] if t["schema"] in included]
    # Preserve the existing Education diagram's two-space style. The other
    # published diagrams use four spaces at each nesting level.
    indent = "  " if schema == "education" else "    "
    nested_indent = indent * 2
    inventory = ["PostgreSQL · SQL → schema.catalog.json"]
    for label, objects in (
        ("EXTENSION", catalog["extensions"]),
        ("SEQUENCE", catalog["sequences"]),
        ("VIEW", catalog["views"]),
        ("FUNCTION", catalog["functions"]),
    ):
        for obj in objects:
            if obj["schema"] in included:
                inventory.append(f"{label} {obj['schema']}.{obj['name']}")
    lines = [
        "// Сформировано автоматически / Generated by scripts/database/export_schema.py",
        "// Только физические внешние ключи / Physical foreign keys only",
        "Project " + schema + " {",
        indent + "database_type: 'PostgreSQL'",
        indent + "Note: " + quote("\n".join(inventory)),
        "}",
        "",
    ]
    external_columns: dict[tuple[str, str], set[str]] = {}
    for table in tables:
        for constraint in table["constraints"]:
            if constraint["kind"] == "f" and constraint["target_schema"] not in included:
                target_schema = constraint["target_schema"]
                target_table = constraint["target_table"]
                if target_schema is None or target_table is None:
                    raise ValueError("Foreign key target is incomplete: " + constraint["name"])
                key = (target_schema, target_table)
                external_columns.setdefault(key, set()).update(constraint["target_columns"] or [])
    for external in catalog.get("external_tables", []) + catalog["tables"]:
        key = (external["schema"], external["name"])
        if key not in external_columns:
            continue
        lines += [
            "// Внешняя ссылка / Referenced columns only",
            "Table " + external["schema"] + "." + identifier(external["name"]) + " {",
        ]
        for column in external["columns"]:
            if column["name"] in external_columns[key]:
                lines.append(
                    indent
                    + identifier(column["name"])
                    + " "
                    + ('"' + column["type"] + '"' if " " in column["type"] else column["type"])
                    + (" [null]" if column["nullable"] else " [not null]")
                )
        lines += [
            indent
            + "Note: 'Полное определение в каталоге владельца / See the owning schema catalog.'",
            "}",
            "",
        ]
    for enum in catalog["enums"]:
        if enum["schema"] in included:
            lines += ["Enum " + enum["schema"] + "." + identifier(enum["name"]) + " {"]
            lines += [indent + '"' + v.replace('"', '\\"') + '"' for v in enum["values"]]
            lines += ["}", ""]
    for table in tables:
        lines += ["Table " + table["schema"] + "." + identifier(table["name"]) + " {"]
        empty_columns: list[str] = []
        primary = next(
            (c["columns"] or empty_columns for c in table["constraints"] if c["kind"] == "p"),
            empty_columns,
        )
        for column in table["columns"]:
            sql_type = column["type"]
            dbml_type = (
                column["type_schema"] + "." + identifier(column["type_name"])
                if column["is_enum"]
                else sql_type.replace(" ", "_")
            )
            # DBML quoted type preserves multiword and array PostgreSQL types.
            if " " in sql_type or "[" in sql_type:
                dbml_type = '"' + sql_type + '"'
            options = ["not null" if not column["nullable"] else "null"]
            if len(primary) == 1 and column["name"] in primary:
                options.insert(0, "pk")
            notes: list[str] = []
            if column["default"] is not None:
                options.append("default: `" + column["default"].replace("`", "\\`") + "`")
            if column["identity"]:
                notes.append("GENERATED " + ("ALWAYS" if column["identity"] == "a" else "BY DEFAULT") + " AS IDENTITY")
            if column["generated"]:
                notes.append(generated_value(table["name"], column))
            if column["comment"]:
                notes.append(bilingual_comment(column["comment"]))
            if notes:
                options.append("note: " + quote("; ".join(notes)))
            lines.append(
                indent
                + identifier(column["name"])
                + " "
                + dbml_type
                + " ["
                + ", ".join(options)
                + "]"
            )
        indexes: list[str] = []
        if len(primary) > 1:
            indexes.append(nested_indent + fields(primary) + " [pk]")
        column_names = {c["name"] for c in table["columns"]}
        for index in table["indexes"]:
            if not index["usable"]:
                raise ValueError(f"Unusable PostgreSQL index: {table['schema']}.{index['name']}")
            # A partial unique index is not an unconditional UNIQUE constraint.
            # DBML cannot preserve INCLUDE/opclass/predicate semantics; retain
            # exact SQL in table notes and the catalog instead of changing it.
            if (
                index["primary"]
                or index["predicate"]
                or index["key_count"] != index["attribute_count"]
                or index["method"] not in ("btree", "hash")
            ):
                continue
            if any(k not in column_names for k in index["keys"]):
                continue
            options = ["name: " + quote(index["name"]), "type: " + index["method"]]
            if index["unique"]:
                options.append("unique")
            indexes.append(nested_indent + fields(index["keys"]) + " [" + ", ".join(options) + "]")
        if indexes:
            lines += [indent + "indexes {"] + indexes + [indent + "}"]
        notes = (
            [bilingual_comment(table["comment"])]
            if table["comment"]
            else []
        )
        notes += [
            c["name"] + ": " + c["definition"] for c in table["constraints"] if c["kind"] != "p"
        ]
        notes += [i["definition"] for i in table["indexes"] if not i["primary"]]
        for trigger in table["triggers"]:
            notes.append(trigger["definition"])
            # pg_get_triggerdef only describes creation. An ALTER can change when a trigger fires.
            mode = trigger["enabled"]
            if mode != "O":
                clause = {"D": "DISABLE", "R": "ENABLE REPLICA", "A": "ENABLE ALWAYS"}[mode]
                target = identifier(table["schema"]) + "." + identifier(table["name"])
                notes.append(f"ALTER TABLE {target} {clause} TRIGGER {identifier(trigger['name'])}")
        if table["rls"] or table["force_rls"]:
            notes.append("ROW LEVEL SECURITY " + json.dumps(table["policies"], ensure_ascii=False))
        if notes:
            if indexes:
                lines.append("")
            lines.append(indent + "Note: " + quote("\n".join(notes)))
        lines += ["}", ""]
    actions = {
        "a": "no action",
        "r": "restrict",
        "c": "cascade",
        "n": "set null",
        "d": "set default",
    }
    for table in tables:
        for c in table["constraints"]:
            if c["kind"] == "f":
                source_columns = c["columns"]
                target_schema = c["target_schema"]
                target_table = c["target_table"]
                target_columns = c["target_columns"]
                if (
                    source_columns is None
                    or target_schema is None
                    or target_table is None
                    or target_columns is None
                ):
                    raise ValueError("Foreign key metadata is incomplete: " + c["name"])
                lines.append(
                    "Ref: "
                    + table["schema"]
                    + "."
                    + identifier(table["name"])
                    + "."
                    + fields(source_columns)
                    + " > "
                    + target_schema
                    + "."
                    + identifier(target_table)
                    + "."
                    + fields(target_columns)
                    + " [delete: "
                    + actions[c["on_delete"]]
                    + ", update: "
                    + actions[c["on_update"]]
                    + "]"
                )
    return "\n".join(lines) + "\n"


def restrict_catalog(catalog: Catalog, plane: str) -> Catalog:
    allowed = PLANE_SCHEMAS[plane]
    known = {s for name, schemas in PLANE_SCHEMAS.items() if name != "commercial" for s in schemas}
    unexpected = set(catalog["schemas"]) - (allowed if plane == "commercial" else known)
    if unexpected:
        raise ValueError("Unmapped PostgreSQL schemas: " + ", ".join(sorted(unexpected)))
    missing = allowed - set(catalog["schemas"])
    if missing:
        raise ValueError("Missing PostgreSQL schemas: " + ", ".join(sorted(missing)))
    external_targets = {
        (constraint["target_schema"], constraint["target_table"])
        for table in catalog["tables"]
        if table["schema"] in allowed
        for constraint in table["constraints"]
        if constraint["kind"] == "f" and constraint["target_schema"] not in allowed
    }
    if external_targets:
        catalog["external_tables"] = [
            table
            for table in catalog.get("external_tables", []) + catalog["tables"]
            if (table["schema"], table["name"]) in external_targets
        ]
        resolved = {(t["schema"], t["name"]) for t in catalog["external_tables"]}
        if resolved != external_targets:
            raise ValueError(f"Missing external tables for {plane}: {external_targets - resolved}")
    catalog["schemas"] = [schema for schema in catalog["schemas"] if schema in allowed]
    catalog["sequences"] = [item for item in catalog["sequences"] if item["schema"] in allowed]
    catalog["extensions"] = [item for item in catalog["extensions"] if item["schema"] in allowed]
    catalog["enums"] = [item for item in catalog["enums"] if item["schema"] in allowed]
    catalog["tables"] = [item for item in catalog["tables"] if item["schema"] in allowed]
    catalog["views"] = [item for item in catalog["views"] if item["schema"] in allowed]
    catalog["functions"] = [item for item in catalog["functions"] if item["schema"] in allowed]
    return catalog


def combine_core(snapshots: dict[str, Catalog]) -> Catalog:
    """Resolve cross-schema FKs against their owner, without duplicate target stubs."""
    parts = [snapshots[name] for name in SNAPSHOTS if name != "commercial"]
    for name, catalog in snapshots.items():
        if set(catalog["schemas"]) != PLANE_SCHEMAS[name]:
            raise ValueError(f"Unexpected schemas in {name}")
    tables = [t for part in parts for t in part["tables"]]
    owners = {(t["schema"], t["name"]): t for t in tables}
    if len(owners) != len(tables):
        raise ValueError("Duplicate table in Core catalogs")
    for part in parts:
        for target in part.get("external_tables", []):
            key = target["schema"], target["name"]
            if owners.get(key) != target:
                raise ValueError("Stale external reference to " + ".".join(key))
    return {
        "server_version": snapshots["core"]["server_version"],
        "schemas": [s for part in parts for s in part["schemas"]],
        "tables": tables,
        "enums": [e for part in parts for e in part["enums"]],
        "views": [v for part in parts for v in part["views"]],
        "functions": [f for part in parts for f in part["functions"]],
        "sequences": [s for part in parts for s in part["sequences"]],
        "extensions": [e for part in parts for e in part["extensions"]],
    }


def migration_manifest(plane: str) -> list[MigrationSource]:
    if plane == "commercial":
        directory, pattern = "apps/control-plane/migrations", "Version*.php"
    elif plane in (
        "education",
        "device_management",
        "storage",
        "chat",
        "realtime",
        "notifications",
        "activity",
        "workspace",
    ):
        directory, pattern = f"apps/backend/migrations/{plane}", "*.sql"
    else:
        directory, pattern = "apps/backend/migrations/sql", "*.sql"
    return [
        {
            "path": p.relative_to(ROOT).as_posix(),
            "sha256": hashlib.sha256(p.read_bytes().replace(b"\r\n", b"\n")).hexdigest(),
        }
        for p in sorted((ROOT / directory).glob(pattern))
    ]


def normalize_function_lines(definition: str) -> str:
    """Match LF migration sources without changing the contents of SQL literals."""
    if "\r\n" not in definition:
        return definition
    body = re.search(
        r"\n LANGUAGE (?:plpgsql|sql)\nAS \$function\$(.*)\$function\$\n\Z", definition, re.S
    )
    if not body:
        return definition
    source = body[1]
    # Only simple, line-local single-quoted literals are unambiguous without
    # a SQL parser. Compare complex bodies verbatim rather than lose a change.
    if re.search(r'--|/\*|[\\$"]', source) or any(
        line.count("'") % 2 for line in source.split("\n")
    ):
        return definition
    return definition[: body.start(1)] + source.replace("\r\n", "\n") + definition[body.end(1) :]


def normalize_media_order(catalog: Catalog, query: Callable[[str], str]) -> bool:
    """Recognize only the proven Workspace-before-Storage upgrade sequence."""
    for table in catalog["tables"]:
        if (table["schema"], table["name"]) != ("media", "assets"):
            continue
        columns = table["columns"]
        if [column["name"] for column in columns[19:26]] != [
            "updated_at",
            "deleted_at",
            "media_state",
            "media_error",
            "processed_at",
            "media_profile_version",
            "probe",
        ]:
            return False
        # Storage checksums have already been verified. Check the other
        # module's migration too, before projecting the fresh-install order.
        workspace = next(
            entry
            for entry in migration_manifest("workspace")
            if Path(entry["path"]).name == "001_universal_workspace.sql"
        )
        verified = query(f"""
            SELECT EXISTS (
                SELECT 1 FROM workspace.module_migrations w
                JOIN storage.module_migrations s ON w.applied_at < s.applied_at
                WHERE w.name = '001_universal_workspace.sql' AND w.sha256 = '{workspace["sha256"]}'
                  AND s.name = '006_media_processing.sql'
            );
        """)
        if verified.strip() != "t":
            return False
        columns.insert(25, columns.pop(20))
        return True
    return False


def snapshot_content(catalog: Catalog, reference: str | None) -> tuple[str, str | None]:
    """Return canonical JSON and any retained build string for the same PostgreSQL major."""
    content = json.dumps(catalog, ensure_ascii=False, indent=2) + "\n"
    if not reference or reference == content:
        return content, None
    previous: str = json.loads(reference)["server_version"]
    version = r"([1-9]\d+)\.\d+(?: \(.+\))?"
    before = re.fullmatch(version, previous)
    after = re.fullmatch(version, catalog["server_version"])
    if before and after and before[1] == after[1]:
        candidate = dict(catalog, server_version=previous)
        if json.dumps(candidate, ensure_ascii=False, indent=2) + "\n" == reference:
            return reference, previous
    return content, None


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--plane",
        choices=[
            "core",
            "commercial",
            "education",
            "device_management",
            "storage",
            "chat",
            "realtime",
            "notifications",
            "activity",
            "workspace",
        ],
        required=True,
    )
    parser.add_argument("--from-snapshot", action="store_true")
    parser.add_argument(
        "--check", action="store_true", help="Read-only comparison; exit 1 on drift"
    )
    source = parser.add_mutually_exclusive_group()
    source.add_argument("--psql", help="Local psql executable instead of Compose")
    source.add_argument(
        "--container",
        help="Read metadata from this exact PostgreSQL container, including an isolated test stack",
    )
    parser.add_argument("--host", default="127.0.0.1")
    parser.add_argument("--port", default="5432")
    parser.add_argument("--database")
    parser.add_argument("--user")
    args = parser.parse_args()
    plane = args.plane
    snapshot = ROOT / SNAPSHOTS[plane]
    reference = snapshot.read_text(encoding="utf-8") if snapshot.exists() else None
    normalized: list[str] = []
    if args.from_snapshot:
        if not reference:
            raise SystemExit(f"Missing or empty schema snapshot for {plane}.")
        catalog = restrict_catalog(decode_catalog(reference), plane)
    else:
        database = args.database or ("platform_commercial" if plane == "commercial" else "platform")
        user = args.user or ("platform_control" if plane == "commercial" else "platform_app")
        command = (
            [args.psql, "-h", args.host, "-p", str(args.port)]
            if args.psql
            else ["docker", "exec", "-i", args.container, "psql"]
            if args.container
            else [
                "docker",
                "compose",
                "--profile",
                "control",
                "exec",
                "-T",
                "control-postgres" if plane == "commercial" else "postgres",
                "psql",
            ]
        )
        command += [
            "-X",
            "-A",
            "-t",
            "-v",
            "ON_ERROR_STOP=1",
            "-U",
            user,
            "-d",
            database,
        ]

        def query(sql: str) -> str:
            return subprocess.run(
                command,
                input=sql,
                text=True,
                encoding="utf-8",
                capture_output=True,
                timeout=60,
                check=True,
            ).stdout

        sql = Path(__file__).with_name("schema_catalog.sql").read_text(encoding="utf-8")
        catalog = restrict_catalog(decode_catalog(query(sql)), plane)
        if plane == "core":
            history_sql = "SELECT COALESCE(json_agg(migration_name ORDER BY migration_name),'[]') FROM public.platform_migrations;"
        elif plane == "commercial":
            history_sql = "SELECT COALESCE(json_agg(version ORDER BY version),'[]') FROM public.doctrine_migration_versions;"
        else:
            history_sql = f"SELECT COALESCE(json_agg(name ORDER BY name),'[]') FROM {plane}.module_migrations;"
        catalog["applied_migrations"] = decode_migration_history(query(history_sql))
        catalog["migration_sources"] = migration_manifest(plane)
        if plane not in ("core", "commercial"):
            hashes = query(
                f"SELECT COALESCE(json_object_agg(name, sha256),'{{}}') FROM {plane}.module_migrations;"
            )
            expected_hashes = {
                Path(item["path"]).name: item["sha256"] for item in catalog["migration_sources"]
            }
            live_hashes = json.loads(hashes)
            compatibility = json.loads(
                (ROOT / "apps/backend/migrations/checksum-compatibility.json").read_text(
                    encoding="utf-8"
                )
            )
            for name, artifact_hash in expected_hashes.items():
                entry = compatibility.get(f"{plane}/{name}")
                if (
                    entry
                    and entry["artifact"] == artifact_hash
                    and entry["recorded"] == live_hashes.get(name)
                ):
                    expected_hashes[name] = entry["recorded"]
            if live_hashes != expected_hashes:
                raise SystemExit("Applied migration checksums do not match the repository.")
        if plane == "storage" and normalize_media_order(catalog, query):
            normalized.append("media.assets.deleted_at:21->26")
    for function in catalog["functions"]:
        definition = normalize_function_lines(function["definition"])
        if definition != function["definition"]:
            normalized.append(f"{function['schema']}.{function['name']}:CRLF->LF")
            function["definition"] = definition
    if catalog.get("migration_sources") != migration_manifest(plane):
        raise SystemExit(
            "Migration source drift: capture a fresh catalog from a fully migrated database."
        )
    applied = sorted(v.rsplit("\\", 1)[-1] for v in catalog.get("applied_migrations", []))
    expected = sorted(
        Path(m["path"]).stem if plane == "commercial" else Path(m["path"]).name
        for m in migration_manifest(plane)
    )
    if applied != expected:
        raise SystemExit(
            "Applied migrations do not match the repository. Do not publish a partial schema diagram."
        )
    content, retained_build = snapshot_content(catalog, reference)
    if retained_build:
        normalized.append(f"server_version:{retained_build}")
    outputs = {snapshot: content}
    for target in PLANE_TARGETS[plane]:
        schema, relative = TARGETS[target]
        if not any(table["schema"] == schema for table in catalog["tables"]):
            raise SystemExit(
                "No " + schema + " tables in the catalog; confirm the migrations are applied."
            )
        outputs[ROOT / relative] = render(catalog, schema)
    changed: list[str] = []
    for path, content in outputs.items():
        if not path.exists() or path.read_text(encoding="utf-8") != content:
            changed.append(path.relative_to(ROOT).as_posix())
            if not args.check:
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text(content, encoding="utf-8", newline="\n")
    print(
        json.dumps(
            {
                "plane": plane,
                "tables": len(catalog["tables"]),
                "server_version": catalog["server_version"],
                "normalized": normalized,
                "changed": changed,
                "check": args.check,
            }
        )
    )
    if args.check and changed:
        raise SystemExit(1)


if __name__ == "__main__":
    main()
