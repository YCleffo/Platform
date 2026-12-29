"""Collect upstream notices for the exact Go modules in the shipped FrankenPHP binary."""

import argparse
import base64
import hashlib
import re
import shutil
import subprocess
import tempfile
import urllib.request
import zipfile
from collections import defaultdict
from concurrent.futures import ThreadPoolExecutor
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
NOTICES = ROOT / "infra/licenses/frankenphp.txt"
INSTALLED = "/usr/local/share/licenses/frankenphp.txt"
FRANKENPHP = "github.com/dunglas/frankenphp"
LICENSE = r"(?:UNLICENSE|LICEN[CS]E|COPYING)(?:-[\w.]+)?(?:\.(?:txt|md|rst))?"
NOTICE_FILE = re.compile(rf"{LICENSE}|(?:NOTICE|PATENTS|COPYRIGHT)(?:\.txt)?", re.I)


@dataclass(frozen=True)
class Module:
    name: str
    version: str
    checksum: str

    @property
    def key(self) -> str:
        return f"{self.name}@{self.version}"

    @property
    def source(self) -> str:
        if self.name == "go":
            return f"https://github.com/golang/go/tree/{self.version}"
        if self.name == FRANKENPHP:
            return f"https://github.com/php/frankenphp/tree/{self.checksum}"
        if self.name in ("github.com/dunglas/mercure", "github.com/dunglas/mercure/caddy"):
            subdir = "/caddy" if self.name.endswith("/caddy") else ""
            return f"https://github.com/dunglas/mercure/tree/{self.version}{subdir}"
        return f"https://pkg.go.dev/mod/{self.key}"

    def entry(self) -> str:
        return f"{self.key}  {self.checksum}\n  {self.source}"


def image_output(image: str, entrypoint: str, argument: str) -> bytes:
    return subprocess.check_output([
        "docker", "run", "--rm", "--pull=never", "--read-only", "--network=none",
        "--cpus=1", "--memory=256m", "--entrypoint", entrypoint, "--", image, argument,
    ])


def inventory(build: str) -> list[Module]:
    go = re.search(r"^go\s+(go[0-9.]+)$", build, re.M)
    revision = re.search(r"^build\s+vcs.revision=([a-f0-9]{40})$", build, re.M)
    if not go or not revision or "vcs.modified=false" not in build:
        raise ValueError("Expected an unmodified, versioned FrankenPHP build")
    modules = [Module("go", go[1], "toolchain")]
    for line in build.splitlines():
        if not line.startswith("dep\t"):
            continue
        _, name, version, *hashes = line.split()
        if name == FRANKENPHP and not hashes:
            modules.append(Module(name, version, revision[1]))
        elif len(hashes) == 1 and hashes[0].startswith("h1:"):
            modules.append(Module(name, version, hashes[0]))
        else:
            raise ValueError(f"Review unverified module {name}")
    if not any(m.name == FRANKENPHP for m in modules):
        raise ValueError("FrankenPHP version missing")
    return modules


def upstream(module: Module) -> dict[str, str]:
    if module.name in ("go", FRANKENPHP):
        url = module.source.replace("github.com", "raw.githubusercontent.com").replace("/tree/", "/")
        names = ["LICENSE", "PATENTS"] if module.name == "go" else ["LICENSE"]
        originals: dict[str, str] = {}
        for name in names:
            with urllib.request.urlopen(f"{url}/{name}", timeout=30) as response:
                originals[name] = response.read().decode()
        return originals

    # Go proxy paths escape uppercase letters. The zip hash covers all files in sorted order.
    escaped = re.sub("[A-Z]", lambda m: "!" + m[0].lower(), module.name)
    url = f"https://proxy.golang.org/{escaped}/@v/{module.version}.zip"
    digest = hashlib.sha256()
    files: dict[str, str] = {}
    with urllib.request.urlopen(url, timeout=60) as response, tempfile.TemporaryFile() as archive:
        shutil.copyfileobj(response, archive)
        with zipfile.ZipFile(archive) as package:
            for filename in sorted(package.namelist()):
                raw = package.read(filename)
                digest.update(f"{hashlib.sha256(raw).hexdigest()}  {filename}\n".encode())
                path = Path(filename.removeprefix(module.key + "/"))
                if NOTICE_FILE.fullmatch(path.name) and not {"testdata", "docs"}.intersection(path.parts):
                    files[path.as_posix()] = raw.decode()
    if "h1:" + base64.b64encode(digest.digest()).decode() != module.checksum:
        raise ValueError(f"Archive differs from the binary's build information for {module.key}")
    if not any(re.fullmatch(LICENSE, name, re.I) for name in files):
        raise ValueError(f"Missing upstream license for {module.key}")
    return files


def collect(modules: list[Module]) -> str:
    by_text: dict[str, list[str]] = defaultdict(list)
    with ThreadPoolExecutor(max_workers=4) as pool:
        sources = {module: pool.submit(upstream, module) for module in modules}
        for module, result in sources.items():
            try:
                files = result.result()
            except Exception as error:
                raise RuntimeError(f"Cannot load notices for {module.key}") from error
            for name, content in sorted(files.items()):
                text = "\n".join(line.rstrip() for line in content.splitlines()).strip("\n")
                if not text:
                    raise ValueError(f"Empty notice for {module.key}/{name}")
                by_text[text].append(f"{module.key}/{name}")
    return "\n\n".join("====\n" + "\n".join(paths) + "\n\n" + text for text, paths in by_text.items()) + "\n"


def render(modules: list[Module], body: str) -> str:
    index = "\n".join(module.entry() for module in modules)
    return (
        "FrankenPHP • Сторонние компоненты / Third-party notices\n\n"
        "Версии и исходники модулей сервера. Одинаковые тексты приведены один раз.\n"
        "Server module versions and sources. Identical texts appear once.\n\n"
        f"{index}\n\nSHA-256 {hashlib.sha256(body.encode()).hexdigest()}\n\n{body}"
    )


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--image", required=True, help="Local production image")
    parser.add_argument("--check", action="store_true", help="Check the inventory and packaged texts offline")
    args = parser.parse_args()
    modules = inventory(image_output(args.image, "frankenphp", "build-info").decode())
    if args.check:
        content = NOTICES.read_text(encoding="utf-8")
        body = content[content.index("====\n"):]
        covered = {line.rpartition("/")[0] for line in body.splitlines()
                   if re.fullmatch(LICENSE, line.rpartition("/")[2], re.I)}
        missing = {module.key for module in modules} - covered
        if missing:
            raise SystemExit(f"Missing licenses for {sorted(missing)}")
        if content != render(modules, body) or image_output(args.image, "cat", INSTALLED) != content.encode():
            raise SystemExit("Stale FrankenPHP notices or incorrect production image")
    else:
        content = render(modules, collect(modules))
        NOTICES.parent.mkdir(parents=True, exist_ok=True)
        NOTICES.write_text(content, encoding="utf-8", newline="\n")
    print(f"{NOTICES.name}: {len(modules) - 1} modules and {modules[0].version}")


if __name__ == "__main__":
    main()
