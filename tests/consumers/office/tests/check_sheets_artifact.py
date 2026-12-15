"""Check the real stand ZIP before the local consumer matrix starts."""

import json
import sys
import zipfile
from pathlib import Path


def check_sheets_artifact(manifest: Path, source: Path) -> None:
    entries = json.loads(manifest.read_text(encoding="utf-8"))["composer"]
    sheets = [item for item in entries if item["name"] == "axiomasoft/vaulter-sheets"]
    if len(sheets) != 1:
        raise SystemExit(f"{manifest} must list one axiomasoft/vaulter-sheets archive, found {len(sheets)}")
    archive = manifest.parent / sheets[0]["path"]
    with zipfile.ZipFile(archive) as package:
        bundled = json.loads(package.read("composer.json"))

    original = json.loads(source.read_text(encoding="utf-8"))
    for package in ("core", "media", "drive", "documents"):
        name = f"axiomasoft/vaulter-{package}"
        expected = original["require"][name]
        actual = bundled["require"].get(name)
        if actual != expected:
            raise SystemExit(f"{archive}!composer.json requires {name} {actual}, expected {expected} from {source}")


if __name__ == "__main__":
    check_sheets_artifact(Path(sys.argv[1]), Path(sys.argv[2]))
