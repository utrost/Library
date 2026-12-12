"""Generate original PDF/comic browser fixtures. The optional large ZIP includes a stored filler."""
import argparse
import shutil
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(next((ROOT / "lib/Metadata/reader").glob("pypdf-*.whl"))))
from pypdf import PdfWriter
from pypdf.generic import DecodedStreamObject, DictionaryObject, NameObject


def pdfs(folder):
    writer = PdfWriter()
    font = DictionaryObject({NameObject("/Type"): NameObject("/Font"), NameObject("/Subtype"): NameObject("/Type1"),
                             NameObject("/BaseFont"): NameObject("/Helvetica")})
    for line in ["First passage. Northern", "Lights continue here. Last passage.", ""]:
        page = writer.add_blank_page(350, 600)
        page[NameObject("/Resources")] = DictionaryObject({NameObject("/Font"): DictionaryObject({NameObject("/F"): font})})
        stream = DecodedStreamObject()
        stream.set_data((f"BT /F 14 Tf 15 500 Td ({line}) Tj ET" if line else "0.5 g 10 20 100 200 re f").encode())
        page[NameObject("/Contents")] = writer._add_object(stream)
    writer.add_outline_item(title="Second chapter", page_number=1)
    writer.write(folder / "Atlas.pdf")
    writer.encrypt("fixture-reader")
    writer.write(folder / "Locked.pdf")
    (folder / "Damaged.pdf").write_bytes(b"%PDF-1.6\nIncomplete")


def comics(folder, large):
    art = (ROOT / "tests/gui/fixtures/reader-bridge.png").read_bytes()
    with zipfile.ZipFile(folder / "Panels.cbz", "w") as archive:
        for i in reversed(range(1, 502)):
            archive.writestr(f"volume/page{i}.png", art if i != 3 else b"damaged")
        archive.writestr("volume/page502.png", b" " * (10 * 1024**2 + 1))
        archive.writestr("readme.txt", "Ignore this entry")
        if large:
            with archive.open("padding.bin", "w", force_zip64=True) as filler:
                block = bytes(1024**2)
                for _ in range(260):
                    filler.write(block)
    shutil.copyfile(ROOT / "tests/fixtures/comic-archives/Fixture4.cbr", folder / "Four.cbz")
    shutil.copyfile(ROOT / "tests/fixtures/comic-archives/Fixture5.cbr", folder / "Five.cbr")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("folder", type=Path)
    parser.add_argument("--large", action="store_true")
    args = parser.parse_args()
    args.folder.mkdir(parents=True, exist_ok=True)
    pdfs(args.folder)
    comics(args.folder, args.large)
