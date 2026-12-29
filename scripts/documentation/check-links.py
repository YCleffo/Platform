"""Check bilingual guides, documented settings, diagrams, local links and health URLs."""

import os
import re
import subprocess
import xml.etree.ElementTree as ET
from collections import Counter
from collections.abc import Iterator
from pathlib import Path
from urllib.parse import unquote

ROOT = Path(__file__).resolve().parents[2]
FENCE = re.compile(r"^\s*(`{3,}|~{3,})(.*)$")
HEADING = re.compile(r"^ {0,3}#{1,6}\s+(.+?)\s*$")
INLINE_LINK = re.compile(r"(?<!\\)\]\(\s*(?:<([^>\n]+)>|((?:\\.|[^\s\\()]|\([^()\n]*\))+))")
REFERENCE_LINK = re.compile(r"^\s*\[[^\]]+\]:\s*(?:<([^>\n]+)>|(\S+))")
HTML_ANCHOR = re.compile(r"<a\s+[^>]*(?:id|name)=[\"']([^\"']+)[\"']", re.IGNORECASE)
URI_SCHEME = re.compile(r"^[A-Za-z][A-Za-z0-9+.-]*:")
HEALTH_REFERENCE = re.compile(
    r"(?:`|https?://[^/\s`]+)(/(?:api/)?health(?:/[\w-]+)*)(?=[`?\s)#]|$)"
)


def repository_files() -> list[Path]:
    names = (
        subprocess.check_output(
            ["git", "ls-files", "-z", "--cached", "--others", "--exclude-standard"],
            cwd=ROOT,
        )
        .decode("utf-8")
        .split("\0")
    )
    paths = {
        ROOT / name for name in names
        if name.endswith(".md") or re.fullmatch(r"\.env(?:\.[\w-]+)*\.example", Path(name).name)
    }
    return sorted(path for path in paths if path.is_file())


def markdown_lines(content: str) -> Iterator[tuple[int, str]]:
    active_fence: str | None = None
    for number, line in enumerate(content.splitlines(), 1):
        match = FENCE.match(line)
        if match:
            marker, remainder = match.groups()
            if active_fence is None:
                active_fence = marker
            elif (
                marker[0] == active_fence[0]
                and len(marker) >= len(active_fence)
                and not remainder.strip()
            ):
                active_fence = None
            continue
        if active_fence is None:
            yield number, line


def anchors(content: str) -> set[str]:
    result: set[str] = set()
    occurrences: Counter[str] = Counter()
    for _, line in markdown_lines(content):
        result.update(HTML_ANCHOR.findall(line))
        match = HEADING.match(line)
        if not match:
            continue
        heading = re.sub(r"\s+#+$", "", match[1])
        heading = re.sub(r"\[([^\]]+)\]\([^)]+\)", r"\1", heading)
        heading = re.sub(r"</?[^>]+>", "", heading)
        slug = re.sub(r"[^\w\s-]", "", heading.lower()).replace(" ", "-")
        candidate = slug
        while candidate in result:
            occurrences[slug] += 1
            candidate = f"{slug}-{occurrences[slug]}"
        result.add(candidate)
    return result


def translations(file: Path) -> tuple[Path, str]:
    if file.parent.parent == ROOT / "apps/control-plane/src/Legal/Documents":
        if file.parent.name == "ru":
            return file.parent.parent / "en" / file.name, "English"
        if file.parent.name == "en":
            return file.parent.parent / "ru" / file.name, "Русский"
    if file.name == "OFL-1.1.ru.md":
        return file.with_name("OFL-1.1.en.md"), "English"
    if file.name == "OFL-1.1.en.md":
        return file.with_name("OFL-1.1.ru.md"), "Русский"
    if file.name.endswith(".en.md"):
        return file.with_name(file.name.removesuffix(".en.md") + ".md"), "Русский"
    return file.with_suffix(".en.md"), "English"


def targets(line: str) -> Iterator[str]:
    for match in INLINE_LINK.finditer(line):
        yield match[1] or match[2]
    reference = REFERENCE_LINK.match(line)
    if reference:
        yield reference[1] or reference[2]


def check_process_diagrams(errors: list[str]) -> int:
    directory = ROOT / "docs/processes"
    sources = {path.stem for path in directory.glob("*.mmd")}
    images = {path.stem for path in (directory / "svg").glob("*.svg")}
    for stem in sorted(sources ^ images):
        errors.append(f"docs/processes/{stem}: missing Mermaid source or SVG")

    # Process flowcharts use one edge per line and stable node IDs across languages.
    # Compare labels and paths, ignoring Chromium-specific layout and coordinates.
    pairs = {stem.removesuffix(".en") for stem in sources}
    for name in sorted(pairs):
        paths: set[str] | None = None
        for stem in (name, f"{name}.en"):
            source = directory / f"{stem}.mmd"
            if stem not in sources:
                errors.append(f"docs/processes/{stem}.mmd: missing language version")
                continue
            if stem not in images:
                continue
            text = source.read_text(encoding="utf-8")
            nodes = {
                match[1]: re.sub(r"^\((.*)\)$", r"\1", match[2])
                for match in re.finditer(r"(\w+)[\[{]([^\]}]+)[\]}]", text)
            }
            edges: dict[str, str] = {}
            occurrences: Counter[str] = Counter()
            for match in re.finditer(
                r"^\s*(\w+)(?:\[.*?\]|\{.*?})? (?:-->(?:\|(.+?)\|)?|-\. (.+?) \.-) (\w+)",
                text, re.MULTILINE,
            ):
                prefix = f"L_{match[1]}_{match[4]}_"
                edges[f"{prefix}{occurrences[prefix]}"] = match[2] or match[3] or ""
                occurrences[prefix] += 1
            if paths is not None and paths != set(edges):
                errors.append(f"{source.name}: process steps differ from the Russian version")
            paths = set(edges)
            image = directory / "svg" / f"{stem}.svg"
            root = ET.parse(image).getroot()
            rendered_nodes: dict[str, str] = {}
            rendered_edges: dict[str, str] = {}
            for element in root.iter():
                classes = element.get("class", "").split()
                if "node" in classes:
                    node_id = element.attrib["id"].split("-")[-2]
                    rendered_nodes[node_id] = "".join(element.itertext()).strip()
                if "flowchart-link" in classes:
                    rendered_edges.setdefault(element.attrib["data-id"], "")
                if "edgeLabel" in classes and element.tag.endswith("}g"):
                    rendered_edges[element[0].attrib["data-id"]] = "".join(element.itertext()).strip()
            if not nodes or nodes != rendered_nodes or not edges or edges != rendered_edges:
                errors.append(f"{image.name}: flowchart differs from {source.name}, run npm run render")
    return len(pairs)


def check_environment(examples: list[Path], sources: dict[Path, str], errors: list[str]) -> int:
    # Only versioned example names are inputs. Never read values from a local .env.
    settings = {
        key for example in examples
        for key in re.findall(r"^([A-Z][A-Z0-9_]*)=", example.read_text(encoding="utf-8-sig"), re.MULTILINE)
    }
    for language, english in (("RU", False), ("EN", True)):
        documented = {
            key for path, content in sources.items()
            if path.name.endswith(".en.md") == english
            and (path.parent != ROOT or path.name in ("README.md", "README.en.md"))
            and ROOT / "docs/database" not in path.parents
            for key in re.findall(r"\b[A-Z][A-Z0-9_]*\b", content)
        }
        if missing := sorted(settings - documented):
            errors.append(f"{language}: missing environment documentation for {', '.join(missing)}")
    return len(settings)


def main() -> None:
    inputs = repository_files()
    files = [path for path in inputs if path.suffix == ".md"]
    examples = [path for path in inputs if path.suffix == ".example"]
    sources = {path: path.read_text(encoding="utf-8") for path in files}
    heading_ids = {path: anchors(content) for path, content in sources.items()}
    api_paths = {
        line.strip().removesuffix(":")
        for name in ("core-runtime.yaml", "control-plane.yaml")
        for line in (ROOT / "contracts" / "openapi" / name).read_text(encoding="utf-8").splitlines()
        if line.startswith("  /") and line.rstrip().endswith(":")
    }
    errors: list[str] = []
    count = 0

    for file, content in sources.items():
        relative = file.relative_to(ROOT).as_posix()
        other, label = translations(file)
        target = Path(os.path.relpath(other, file.parent)).as_posix()
        if other not in sources:
            # The root audit checklist is maintained in Russian only. Its links
            # and operational examples are checked like those in other files.
            if relative != "AUDIT.md":
                errors.append(f"{relative}: missing language version {other.name}")
        elif f"[{label}]({target})" not in "\n".join(content.splitlines()[:8]):
            errors.append(f"{relative}: missing language switch to {other.name}")

        # Operational examples include commands in fenced code blocks as well as inline URLs.
        if relative.startswith("docs/operations/") or file.parent == ROOT:
            for number, line in enumerate(content.splitlines(), 1):
                for endpoint in HEALTH_REFERENCE.findall(line):
                    if endpoint not in api_paths:
                        errors.append(f"{relative}:{number}: unknown health endpoint {endpoint}")

        for number, line in markdown_lines(content):
            for target in targets(line):
                if URI_SCHEME.match(target) or target.startswith("//"):
                    continue
                path_part, separator, fragment = target.partition("#")
                path = (file.parent / unquote(path_part)).resolve() if path_part else file
                count += 1
                if not path.is_relative_to(ROOT) or not path.exists():
                    errors.append(f"{relative}:{number}: missing target {target}")
                    continue
                if separator and fragment and path.is_file() and path.suffix == ".md":
                    ids = heading_ids.get(path)
                    if ids is None:
                        ids = anchors(path.read_text(encoding="utf-8"))
                        heading_ids[path] = ids
                    if unquote(fragment) not in ids:
                        errors.append(f"{relative}:{number}: missing heading {target}")

    settings = check_environment(examples, sources, errors)
    diagrams = check_process_diagrams(errors)
    if errors:
        print("\n".join(errors))
        raise SystemExit(1)
    print(f"PASS: {len(files) // 2} language pairs, {diagrams} diagram pairs, {settings} settings, {count} local Markdown links and fragments")


if __name__ == "__main__":
    main()
