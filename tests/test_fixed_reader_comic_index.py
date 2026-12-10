"""The index is derived from content and contains only unambiguous raster pages."""
import base64
import json
import subprocess
import sys
import zipfile
from pathlib import Path

HELPER = Path(__file__).resolve().parents[1] / "lib/Metadata/reader/comic_pages.py"


def read(source, *args):
    return subprocess.run(
        ["bash", "-c", 'exec "$@" 3<"$source"', "reader", sys.executable, "-I", str(HELPER), *args],
        env={"source": str(source)}, check=True, capture_output=True,
    ).stdout


def test_nested_natural_order_and_literal_selection(tmp_path):
    comic = tmp_path / "exchanged.cbr"
    with zipfile.ZipFile(comic, "w") as archive:
        for name in ["vol2/p10.jpg", "vol2/p2.png", "vol1/p5.webp", "../outside.jpg", "readme.txt"]:
            archive.writestr(name, name)
    index = json.loads(read(comic))
    assert index["kind"] == "zip"
    assert [page["name"] for page in index["pages"]] == ["vol1/p5.webp", "vol2/p2.png", "vol2/p10.jpg"]
    member = base64.b64encode(json.dumps(index["pages"][-1]).encode()).decode()
    assert read(comic, member) == b"vol2/p10.jpg"


def test_oversized_page_keeps_its_place(tmp_path):
    comic = tmp_path / "limits.cbz"
    with zipfile.ZipFile(comic, "w") as archive:
        archive.writestr("1.jpg", bytes(10 * 1024**2 + 1))
        archive.writestr("2.png", "small")
    first, second = json.loads(read(comic))["pages"]
    assert first["skip"] == "page-size"
    assert "skip" not in second
