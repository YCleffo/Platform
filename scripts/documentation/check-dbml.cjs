const fs = require("node:fs");
const path = require("node:path");
const assert = require("node:assert/strict");
const { Parser } = require("@dbml/core");
const root = path.resolve(__dirname, "../..");
const cases = [
    ["core", "core/schema.catalog.json", "core/Core_v2.dbml"],
    [
        "platform_runtime",
        "core/schema.catalog.json",
        "runtime/Platform_Runtime_v1.dbml",
    ],
    [
        "commercial",
        "commercial/schema.catalog.json",
        "commercial/Commercial_ControlPlane_v2.dbml",
    ],
    ["education", "education/schema.catalog.json", "education/Education_v1.dbml"],
    [
        "device_management",
        "device_management/schema.catalog.json",
        "device_management/DeviceManagement_v1.dbml",
    ],
    ["storage", "storage/schema.catalog.json", "storage/Storage_v1.dbml"],
    ["media", "storage/schema.catalog.json", "media/Media_v1.dbml"],
    ["chat", "chat/schema.catalog.json", "chat/Chat_v1.dbml"],
    ["realtime", "realtime/schema.catalog.json", "realtime/Realtime_v1.dbml"],
    ["notifications", "notifications/schema.catalog.json", "notifications/Notifications_v1.dbml"],
    ["activity", "activity/schema.catalog.json", "activity/Activity_v1.dbml"],
    ["workspace", "workspace/schema.catalog.json", "workspace/Workspace_v1.dbml"],
];
const catalogs = new Map(
    [...new Set(cases.map(([, file]) => file))].map((file) => [
        file,
        JSON.parse(fs.readFileSync(path.join(root, "docs/database", file), "utf8")),
    ]),
);
const core = [...catalogs.values()].filter((c) => !c.schemas.includes("commercial"));
cases.push([null, null, "Platform_Core.dbml"]);
for (const [primary, catalogFile, dbmlFile] of cases) {
    const sources = catalogFile ? [catalogs.get(catalogFile)] : core;
    const included = new Set(primary ? [primary] : core.flatMap((c) => c.schemas));
    if (primary === "core" || primary === "commercial") included.add("public");
    const entries = (key) => sources.flatMap((c) => c[key]).filter((item) => included.has(item.schema));
    const db = Parser.parse(
        fs.readFileSync(path.join(root, "docs/database", dbmlFile), "utf8"),
        "dbml",
    );
    const parsed = db.schemas.flatMap((s) =>
        included.has(s.name) ? s.tables.map((t) => ({ schema: s.name, table: t })) : [],
    );
    const expected = entries("tables");
    const references = new Map();
    for (const table of expected) {
        for (const key of table.constraints) {
            if (key.kind !== "f" || included.has(key.target_schema)) continue;
            const name = key.target_schema + "." + key.target_table;
            if (!references.has(name)) references.set(name, new Set());
            for (const column of key.target_columns) references.get(name).add(column);
        }
    }
    const external = db.schemas.flatMap((schema) =>
        included.has(schema.name) ? [] : schema.tables.map((table) => [schema.name, table]),
    );
    assert.equal(external.length, references.size, dbmlFile + " referenced tables");
    for (const [schema, table] of external) {
        const name = schema + "." + table.name;
        const columns = references.get(name);
        assert.ok(columns, dbmlFile + " unexpected external table " + name);
        const owner = core.flatMap((c) => c.tables).find((t) => t.schema === schema && t.name === table.name);
        assert.ok(owner, name + " owner");
        assert.deepEqual(
            table.fields.map((field) => [field.name, field.type.type_name, Boolean(field.not_null)]),
            owner.columns.filter((c) => columns.has(c.name)).map((c) => [c.name, c.type, !c.nullable]),
            name + " referenced column definitions",
        );
        references.delete(name);
    }
    for (const [key, label] of Object.entries({
        sequences: "SEQUENCE", extensions: "EXTENSION", functions: "FUNCTION", views: "VIEW",
    })) {
        const actual = db.note.split("\\n").filter((line) => line.startsWith(label + " "));
        assert.deepEqual(actual.sort(), entries(key).map((obj) => label + " " + obj.schema + "." + obj.name).sort(), dbmlFile + " " + key);
    }
    assert.equal(parsed.length, expected.length, dbmlFile + " table count");
    for (const table of expected) {
        const schema = table.schema;
        const actual = parsed.find(
            (t) => t.schema === schema && t.table.name === table.name,
        )?.table;
        assert.ok(actual, "Missing " + schema + "." + table.name);
        assert.deepEqual(
            actual.fields.map((f) => f.name),
            table.columns.map((c) => c.name),
            table.name + " columns",
        );
        for (const column of table.columns) {
            const field = actual.fields.find((f) => f.name === column.name);
            const label = schema + "." + table.name + "." + column.name;
            assert.equal(
                Boolean(field.not_null),
                !column.nullable,
                label + " nullability",
            );
            const type =
                (field.type.schemaName ? field.type.schemaName + "." : "") +
                field.type.type_name;
            assert.equal(
                type,
                column.is_enum
                    ? column.type_schema + "." + column.type_name
                    : column.type,
                label + " PostgreSQL type",
            );
            assert.equal(
                field.dbdefault?.value ?? null,
                column.default,
                label + " default",
            );
            if (column.generated) {
                const mode = {s: "STORED", v: "VIRTUAL"}[column.generated];
                assert.ok(mode && column.generated_expression, label + " generation mode");
                assert.ok(field.note.includes(`GENERATED ALWAYS AS (${column.generated_expression}) ${mode}`), label + " generated expression");
            }
            if (column.identity) {
                const mode = column.identity === "a" ? "ALWAYS" : "BY DEFAULT";
                assert.ok(field.note.includes(`GENERATED ${mode} AS IDENTITY`), label + " identity");
            }
        }
        // DBML preserves backslashes and newline escapes in parsed notes.
        const checkNote = (sql, name) => {
            const escaped = sql.replaceAll("\\", "\\\\").replaceAll("\r", "").replaceAll("\n", "\\n");
            assert.ok(actual.note?.includes(escaped), schema + "." + table.name + " missing SQL for " + name);
        };
        for (const constraint of table.constraints) {
            if (constraint.kind !== "p") checkNote(constraint.name + ": " + constraint.definition, constraint.name);
        }
        for (const index of table.indexes) {
            assert.equal(index.usable, true, index.name + " index availability");
            if (!index.primary) checkNote(index.definition, index.name);
        }
        for (const trigger of table.triggers) {
            checkNote(trigger.definition, trigger.name);
            if (trigger.enabled === "O") continue;
            const clause = { A: "ENABLE ALWAYS", R: "ENABLE REPLICA", D: "DISABLE" }[trigger.enabled];
            assert.ok(clause, trigger.name + " trigger mode");
            checkNote("ALTER TABLE " + schema + "." + table.name + " " + clause + " TRIGGER " + trigger.name, trigger.name);
        }
        const primary =
            table.constraints.find((c) => c.kind === "p")?.columns ?? [];
        const parsedPrimary =
            actual.indexes.find((i) => i.pk)?.columns.map((c) => c.value) ??
            actual.fields.filter((f) => f.pk).map((f) => f.name);
        assert.deepEqual(parsedPrimary, primary, table.name + " primary key");
        const names = new Set(table.columns.map((c) => c.name));
        const represented = table.indexes.filter(
            (i) =>
                !i.primary &&
                !i.predicate &&
                i.key_count === i.attribute_count &&
                ["btree", "hash"].includes(i.method) &&
                i.keys.every((k) => names.has(k)),
        );
        assert.equal(
            actual.indexes.filter((i) => !i.pk).length,
            represented.length,
            table.name + " representable indexes",
        );
        for (const index of represented) {
            const parsedIndex = actual.indexes.find(
                (i) => i.name === index.name,
            );
            assert.ok(parsedIndex, table.name + " index " + index.name);
            assert.equal(
                Boolean(parsedIndex.unique),
                index.unique,
                index.name + " uniqueness",
            );
            assert.equal(
                parsedIndex.type,
                index.method,
                index.name + " method",
            );
            assert.deepEqual(
                parsedIndex.columns.map((c) => c.value),
                index.keys,
                index.name + " columns",
            );
        }
    }
    const refs = db.schemas.flatMap((s) => s.refs);
    const foreignKeys = expected.flatMap((t) =>
        t.constraints
            .filter((c) => c.kind === "f")
            .map((c) => ({ schema: t.schema, table: t.name, constraint: c })),
    );
    assert.equal(refs.length, foreignKeys.length, dbmlFile + " foreign keys");
    for (const { schema, table, constraint: c } of foreignKeys) {
        const actions = {
            a: "no action",
            r: "restrict",
            c: "cascade",
            n: "set null",
            d: "set default",
        };
        const matched = refs.findIndex(
            (r) =>
                r.endpoints.some(
                    (e) =>
                        e.relation === "*" &&
                        e.schemaName === schema &&
                        e.tableName === table &&
                        JSON.stringify(e.fieldNames) ===
                            JSON.stringify(c.columns),
                ) &&
                r.endpoints.some(
                    (e) =>
                        e.relation === "1" &&
                        e.schemaName === c.target_schema &&
                        e.tableName === c.target_table &&
                        JSON.stringify(e.fieldNames) ===
                            JSON.stringify(c.target_columns),
                ) &&
                r.onDelete === actions[c.on_delete] &&
                r.onUpdate === actions[c.on_update],
        );
        assert.notEqual(matched, -1, schema + "." + table + " FK " + c.name + " and referential actions");
        refs.splice(matched, 1);
    }
    assert.equal(db.schemas.flatMap((s) => s.enums).length, entries("enums").length, dbmlFile + " enum count");
    for (const enumType of entries("enums")) {
        const schema = enumType.schema;
        const actual = db.schemas
            .find((s) => s.name === schema)
            ?.enums.find((e) => e.name === enumType.name);
        assert.ok(actual, schema + "." + enumType.name + " enum");
        assert.deepEqual(
            actual.values.map((v) => v.name),
            enumType.values,
            enumType.name + " enum values",
        );
    }
    console.log(
        "PASS",
        dbmlFile,
        expected.length + " tables",
        foreignKeys.length + " physical foreign keys",
    );
}
