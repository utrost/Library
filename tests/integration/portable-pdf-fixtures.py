"""Generate synthetic PDF covers. --large adds a sparse, exactly 2 GiB local file."""
import argparse
import re
import sys
from pathlib import Path

vendor = Path(__file__).resolve().parents[2] / "lib/Metadata/reader"
sys.path.insert(0, str(next(vendor.glob("pypdf-*.whl"))))
from pypdf import PdfWriter
from pypdf.generic import DecodedStreamObject, NameObject

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("folder", type=Path)
parser.add_argument("--large", action="store_true")
args = parser.parse_args()
args.folder.mkdir(exist_ok=True)

for label in ["Red", "Locked", "Budget", "Stale", "Offscreen"]:
    writer = PdfWriter()
    for index, colour in enumerate([b"1 0 0", b"0 0 1"]):
        page = writer.add_blank_page(220, 310)
        content = DecodedStreamObject()
        padding = b" " * 9300000 if label == "Budget" and index == 0 else b""
        content.set_data(padding + colour + b" rg 0 0 220 310 re f")
        page[NameObject("/Contents")] = writer._add_object(content)
    writer.add_metadata({"/Title": "Portable " + label})
    if label == "Locked":
        writer.encrypt("test-only")
    writer.write(args.folder / (label + ".pdf"))

(args.folder / "Damaged.pdf").write_bytes(b"%PDF-1.6\ninvalid\n")

if args.large:
    # NUL is PDF whitespace. Place a sparse gap before the xref, preserving object offsets.
    red = (args.folder / "Red.pdf").read_bytes().replace(b"/Title (Portable Red)", b"/Title (Portable Big)")
    marker = re.search(rb"startxref\s+(\d+)\s+%%EOF\s*$", red)
    original = int(marker[1])
    tail = red[original:marker.start(1)] + b"0000000000" + red[marker.end(1):]
    offset = (2 << 30) - len(tail)
    with (args.folder / "Large.pdf").open("wb") as target:
        target.write(red[:original])
        target.seek(offset)
        target.write(tail.replace(b"startxref\n0000000000", f"startxref\n{offset}".encode()))
        assert target.tell() == 2 << 30
