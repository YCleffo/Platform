"""Shared types for the JSON emitted by schema_catalog.sql and saved snapshots."""

import json
from typing import NotRequired, TypedDict, cast


class NamedDefinition(TypedDict):
    name: str
    definition: str


class SchemaDefinition(NamedDefinition):
    schema: str


class ExtensionDefinition(TypedDict):
    schema: str
    name: str
    version: str


class SequenceDefinition(TypedDict):
    schema: str
    name: str
    type: str
    start: int
    increment: int
    minimum: int
    maximum: int
    cache: int
    cycle: bool
    owner_schema: str | None
    owner_table: str | None
    owner_column: str | None


class EnumDefinition(TypedDict):
    schema: str
    name: str
    values: list[str]


class ColumnDefinition(TypedDict):
    name: str
    type: str
    type_schema: str
    type_name: str
    is_enum: bool
    nullable: bool
    default: str | None
    identity: str
    generated: str
    generated_expression: NotRequired[str]
    comment: str | None


class ConstraintDefinition(NamedDefinition):
    kind: str
    columns: list[str] | None
    deferrable: bool
    initially_deferred: bool
    target_schema: str | None
    target_table: str | None
    target_columns: list[str] | None
    on_update: str
    on_delete: str


class TriggerDefinition(NamedDefinition):
    enabled: str


class IndexDefinition(NamedDefinition):
    usable: bool
    primary: bool
    unique: bool
    predicate: str | None
    method: str
    key_count: int
    attribute_count: int
    keys: list[str]


class PolicyDefinition(TypedDict):
    name: str
    command: str
    using: str | None
    check: str | None


class TableDefinition(TypedDict):
    schema: str
    name: str
    comment: str | None
    rls: bool
    force_rls: bool
    columns: list[ColumnDefinition]
    constraints: list[ConstraintDefinition]
    indexes: list[IndexDefinition]
    triggers: list[TriggerDefinition]
    policies: list[PolicyDefinition]


class MigrationSource(TypedDict):
    path: str
    sha256: str


class Catalog(TypedDict):
    server_version: str
    schemas: list[str]
    sequences: list[SequenceDefinition]
    extensions: list[ExtensionDefinition]
    enums: list[EnumDefinition]
    tables: list[TableDefinition]
    views: list[SchemaDefinition]
    functions: list[SchemaDefinition]
    applied_migrations: NotRequired[list[str]]
    migration_sources: NotRequired[list[MigrationSource]]
    external_tables: NotRequired[list[TableDefinition]]


def decode_catalog(content: str) -> Catalog:
    """Decode the internal SQL contract; JSON itself carries no Python types."""
    value: object = json.loads(content)
    if not isinstance(value, dict):
        raise TypeError("PostgreSQL catalog must be a JSON object.")
    catalog = cast(Catalog, value)
    for field in ("schemas", "sequences", "extensions", "enums", "tables", "views", "functions"):
        if not isinstance(catalog.get(field), list):
            raise TypeError(f"PostgreSQL catalog field {field!r} must be an array.")
    return catalog


def decode_migration_history(content: str) -> list[str]:
    value: object = json.loads(content)
    if not isinstance(value, list):
        raise TypeError("Migration history must be a JSON array.")
    items = cast(list[object], value)
    if not all(isinstance(item, str) for item in items):
        raise TypeError("Migration history entries must be strings.")
    return cast(list[str], items)
