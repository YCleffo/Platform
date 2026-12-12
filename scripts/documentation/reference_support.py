"""Shared Markdown localization and PostgreSQL inventory rendering."""

from __future__ import annotations

from collections.abc import Callable, Iterable, Sequence
from enum import StrEnum
from pathlib import Path
from typing import TYPE_CHECKING

if TYPE_CHECKING:
    from scripts.database.catalog_types import TableDefinition

ROOT = Path(__file__).resolve().parents[2]


class Language(StrEnum):
    RUSSIAN = "ru"
    ENGLISH = "en"

    def pick(self, russian: str, english: str) -> str:
        return russian if self is Language.RUSSIAN else english


def write_reference(primary: Path, render: Callable[[Language], list[str]], *, check: bool) -> None:
    english = primary.with_suffix(".en.md")
    for language, output in (
        (Language.RUSSIAN, primary),
        (Language.ENGLISH, english),
    ):
        lines = render(language)
        switch = language.pick(
            f"Русский · [English]({english.name})",
            f"[Русский]({primary.name}) · English",
        )
        lines[2:2] = [switch, ""]
        content = "\n".join(lines).rstrip() + "\n"
        relative = output.relative_to(ROOT)
        if check:
            if not output.is_file() or output.read_text(encoding="utf-8") != content:
                raise SystemExit(f"Generated reference drift: {relative}")
            print(f"PASS: {relative}")
        else:
            output.write_text(content, encoding="utf-8", newline="\n")
            print(f"Generated: {relative}")


def metrics_header(language: Language) -> list[str]:
    return [
        language.pick(
            "| Схема | Таблицы | Столбцы | Внешние ключи | Проверки CHECK | Индексы | Пользовательские триггеры |",
            "| Schema | Tables | Columns | Foreign keys | CHECK constraints | Indexes | User-defined triggers |",
        ),
        "| --- | ---: | ---: | ---: | ---: | ---: | ---: |",
    ]


def metrics_row(schema: str, tables: Sequence[TableDefinition]) -> str:
    values = [
        len(tables),
        sum(len(table["columns"]) for table in tables),
        sum(c["kind"] == "f" for table in tables for c in table["constraints"]),
        sum(c["kind"] == "c" for table in tables for c in table["constraints"]),
        sum(len(table["indexes"]) for table in tables),
        sum(len(table["triggers"]) for table in tables),
    ]
    return "| `" + schema + "` | " + " | ".join(str(value) for value in values) + " |"


def load_php(directories: Iterable[Path], *, exclude_generated: bool = False) -> dict[Path, str]:
    return {
        path: path.read_text(encoding="utf-8")
        for directory in directories
        for path in directory.rglob("*.php")
        if not (exclude_generated and "_generated" in path.parts)
    }


def coverage_index(
    tables: Sequence[TableDefinition], source: dict[Path, str], tests: dict[Path, str]
) -> dict[str, tuple[list[Path], list[Path]]]:
    def matches(name: str, files: dict[Path, str]) -> list[Path]:
        return sorted(
            (path for path, content in files.items() if name in content),
            key=lambda path: path.relative_to(ROOT).as_posix(),
        )[:3]

    names = (f"{table['schema']}.{table['name']}" for table in tables)
    return {name: (matches(name, source), matches(name, tests)) for name in names}


def coverage_rows(language: Language, index: dict[str, tuple[list[Path], list[Path]]]) -> list[str]:
    def links(paths: Sequence[Path]) -> str:
        return ", ".join(
            f"[{path.stem}](../{path.relative_to(ROOT).as_posix()})" for path in paths
        ) or language.pick(
            "Нет прямой SQL-строки; смотрите прикладные тесты сценариев",
            "No direct SQL reference; see application scenario tests",
        )

    return [
        language.pick(
            "| Физическая таблица | Прямые ссылки на исходники (до 3) | Прямые ссылки на тесты (до 3) |",
            "| Physical table | Direct source references (up to 3) | Direct test references (up to 3) |",
        ),
        "| --- | --- | --- |",
        *(
            f"| `{name}` | {links(owners)} | {links(checks)} |"
            for name, (owners, checks) in index.items()
        ),
    ]
