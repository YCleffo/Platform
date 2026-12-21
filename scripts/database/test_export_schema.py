"""Catalog comparison must distinguish migration history from schema drift."""

import unittest

from scripts.database.catalog_types import Catalog, decode_catalog
from scripts.database.export_schema import (
    ROOT,
    SNAPSHOTS,
    normalize_function_lines,
    normalize_media_order,
    render,
    snapshot_content,
)


def load_catalog(plane: str) -> Catalog:
    return decode_catalog((ROOT / SNAPSHOTS[plane]).read_text(encoding="utf-8"))


class SchemaComparisonTest(unittest.TestCase):
    def test_generated_columns_show_the_expression_and_mode_without_a_default(self) -> None:
        catalog = load_catalog("core")
        persons = next(
            t for t in catalog["tables"] if t["schema"] == "core" and t["name"] == "persons"
        )
        column = next(c for c in persons["columns"] if c["name"] == "display_name")
        for kind, mode in (("s", "STORED"), ("v", "VIRTUAL")):
            column["generated"] = kind
            column["generated_expression"] = "upper(given_name)"
            dbml = render(catalog, "core")
            note = f"GENERATED ALWAYS AS (upper(given_name)) {mode}"
            lines = [line for line in dbml.splitlines() if note in line]
            self.assertEqual(len(lines), 1)
            self.assertNotIn("default:", lines[0])
        del column["generated_expression"]
        with self.assertRaisesRegex(ValueError, "persons.display_name"):
            render(catalog, "core")

    def test_patch_release_only_preserves_capture_metadata(self) -> None:
        catalog = load_catalog("commercial")
        catalog["server_version"] = "18.7 (Debian 18.7-1)"
        reference, _ = snapshot_content(catalog, None)
        catalog["server_version"] = "18.6"
        self.assertEqual(snapshot_content(catalog, reference), (reference, "18.7 (Debian 18.7-1)"))
        self.assertEqual(catalog["server_version"], "18.6")
        for release in ("19.0", "18beta1"):
            catalog["server_version"] = release
            self.assertNotEqual(snapshot_content(catalog, reference)[0], reference)

    def test_build_change_does_not_mask_schema_changes(self) -> None:
        catalog = load_catalog("storage")
        catalog["server_version"] = "18.7"
        reference, _ = snapshot_content(catalog, None)
        catalog["server_version"] = "18.6"
        table = next(table for table in catalog["tables"] if table["name"] == "conflicts")
        column = next(column for column in table["columns"] if column["name"] == "server_version")
        column["type"] = "bigint"
        content, retained = snapshot_content(catalog, reference)
        self.assertIsNone(retained)
        self.assertNotEqual(content, reference)
        self.assertEqual(decode_catalog(content), catalog)

    def test_function_body_line_endings_are_portable(self) -> None:
        definition = next(
            function["definition"]
            for function in load_catalog("core")["functions"]
            if function["name"] == "reject_audit_identity_update"
        )
        head, body, end = definition.split("$function$")
        windows = "$function$".join([head, body.replace("\n", "\r\n"), end])
        self.assertEqual(normalize_function_lines(windows), definition)
        self.assertNotEqual(normalize_function_lines(windows.replace("42501", "P0001")), definition)

    def test_multiline_literals_keep_line_endings(self) -> None:
        for literal in ("'first\r\nsecond'", "$q$first\r\nsecond$q$", '"first\r\nsecond"'):
            definition = f" LANGUAGE sql\nAS $function$SELECT {literal};$function$\n"
            definition = "CREATE FUNCTION test() RETURNS text\n" + definition
            self.assertEqual(normalize_function_lines(definition), definition)

    def test_verified_upgrade_reproduces_fresh_catalog_and_dbml(self) -> None:
        catalog = load_catalog("storage")
        fresh, _ = snapshot_content(catalog, None)
        dbml = render(catalog, "media")
        columns = next(
            t["columns"]
            for t in catalog["tables"]
            if (t["schema"], t["name"]) == ("media", "assets")
        )
        self.assertFalse(normalize_media_order(catalog, lambda sql: self.fail(sql)))
        columns.insert(20, columns.pop(25))
        self.assertFalse(normalize_media_order(catalog, lambda _: "f"))
        self.assertNotEqual(snapshot_content(catalog, fresh)[0], fresh)
        self.assertTrue(normalize_media_order(catalog, lambda _: "t\n"))
        self.assertEqual(snapshot_content(catalog, fresh)[0], fresh)
        self.assertEqual(render(catalog, "media"), dbml)

    def test_other_ordinals_and_changed_column_definitions_still_fail(self) -> None:
        catalog = load_catalog("storage")
        fresh, _ = snapshot_content(catalog, None)
        columns = next(
            t["columns"]
            for t in catalog["tables"]
            if (t["schema"], t["name"]) == ("media", "assets")
        )
        columns.insert(21, columns.pop(25))
        self.assertFalse(normalize_media_order(catalog, lambda _: "t"))
        self.assertNotEqual(snapshot_content(catalog, fresh)[0], fresh)
        columns.insert(20, columns.pop(21))
        columns[20]["nullable"] = False
        self.assertTrue(normalize_media_order(catalog, lambda _: "t"))
        self.assertNotEqual(snapshot_content(catalog, fresh)[0], fresh)
