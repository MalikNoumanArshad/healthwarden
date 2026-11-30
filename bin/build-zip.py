#!/usr/bin/env python3
"""Build the installable plugin ZIP (dist/sitepulse-health-monitor-<version>.zip).

Only the plugin folder is packaged. Development files are excluded, and the build
fails if the version numbers in sitepulse.php and readme.txt disagree.

Usage: python bin/build-zip.py
"""

import pathlib
import re
import sys
import zipfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
SLUG = "sitepulse-health-monitor"
PLUGIN = ROOT / SLUG
DIST = ROOT / "dist"
EXCLUDE_NAMES = {".DS_Store", "Thumbs.db", ".gitkeep"}
EXCLUDE_SUFFIXES = {".map", ".log", ".orig", ".bak"}


def read(path: pathlib.Path) -> str:
    return path.read_text(encoding="utf-8")


def versions() -> dict:
    main = read(PLUGIN / "sitepulse.php")
    readme = read(PLUGIN / "readme.txt")
    found = {
        "header": re.search(r"^\s*\*\s*Version:\s*(\S+)", main, re.M),
        "constant": re.search(r"define\(\s*'SITEPULSE_VERSION',\s*'([^']+)'", main),
        "stable_tag": re.search(r"^Stable tag:\s*(\S+)", readme, re.M),
    }
    missing = [name for name, match in found.items() if not match]
    if missing:
        sys.exit("Could not find version in: " + ", ".join(missing))
    return {name: match.group(1) for name, match in found.items()}


def main() -> None:
    found = versions()
    if len(set(found.values())) != 1:
        sys.exit(f"Version mismatch: {found}")
    version = found["header"]

    DIST.mkdir(exist_ok=True)
    target = DIST / f"{SLUG}-{version}.zip"
    files = sorted(
        p for p in PLUGIN.rglob("*")
        if p.is_file() and p.name not in EXCLUDE_NAMES and p.suffix not in EXCLUDE_SUFFIXES
    )
    with zipfile.ZipFile(target, "w", zipfile.ZIP_DEFLATED) as archive:
        for path in files:
            archive.write(path, pathlib.PurePosixPath(SLUG, *path.relative_to(PLUGIN).parts))

    size = target.stat().st_size / 1024
    print(f"Built {target.relative_to(ROOT)} ({len(files)} files, {size:.0f} KB)")


if __name__ == "__main__":
    main()
