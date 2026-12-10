"""Generate original fixed-size EPUB/PDF fixtures for the online reader benchmark."""
import argparse
import struct
import zipfile
import zlib
from pathlib import Path

MIB = 1024 * 1024
PAGES = 256
LATE = 231
SMALL_ART = Path(__file__).resolve().parents[2] / "tests/gui/fixtures/reader-bridge.png"


def chunk(kind, payload):
    return struct.pack(">I", len(payload)) + kind + payload + struct.pack(">I", zlib.crc32(kind + payload))


def picture(rows):
    # A printable grayscale gradient. Store the pixels so file size follows the artwork.
    row = b"\0" + bytes(range(256)) * 8
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 2048, rows, 8, 0, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress(row * rows, level=0)) + chunk(b"IEND", b""))


def epub(path, size):
    title = path.stem
    entries = [
        ("mimetype", b"application/epub+zip"),
        ("META-INF/container.xml", b'<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>'),
    ]
    manifest = ['<item id="nav" href="contents.xhtml" media-type="application/xhtml+xml" properties="nav"/>',
                '<item id="css" href="layout.css" media-type="text/css"/>']
    spine = []
    toc = []
    small = SMALL_ART.read_bytes()
    # Reserve room for markup; distribute almost all bytes across actual illustrated pages.
    rows = (size - 2 * MIB) // ((PAGES - 2) * 2050)
    art = picture(rows)
    for page in range(1, PAGES + 1):
        name = f"section-{page}.xhtml"
        src = f"art-{page}.png"
        label = f"Section {page}"
        text = "Cobaltneedle" if page == LATE else "Illustrated field notes."
        manifest.extend([f'<item id="p{page}" href="{name}" media-type="application/xhtml+xml"/>',
                         f'<item id="a{page}" href="{src}" media-type="image/png"/>'])
        spine.append(f'<itemref idref="p{page}"/>')
        toc.append(f'<li><a href="{name}">{label}</a></li>')
        entries.extend([(name, f'<html xmlns="http://www.w3.org/1999/xhtml"><head><title>{label}</title></head><body><h1>{label}</h1><p>{text}</p><img src="{src}" alt="Field illustration"/></body></html>'.encode()),
                        (src, small if page in (1, LATE) else art)])
    entries.append(("contents.xhtml", ('<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Contents</title></head><body><nav epub:type="toc"><ol>'+''.join(toc)+'</ol></nav></body></html>').encode()))
    entries.append(("package.opf", (f'<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:identifier id="uid">urn:fixture:{title}</dc:identifier><dc:title>{title}</dc:title><dc:language>en</dc:language><meta property="dcterms:modified">2026-01-01T00:00:00Z</meta></metadata><manifest>'+''.join(manifest)+'</manifest><spine>'+''.join(spine)+'</spine></package>').encode()))
    entries.append(("layout.css", b"/**/"))
    # Stored entries, no extra fields, offsets below the ZIP64 boundary.
    remaining = size - 22 - sum(76 + 2 * len(name) + len(data) for name, data in entries)
    if remaining < 0:
        raise ValueError("Insufficient space for EPUB layout")
    entries[-1] = ("layout.css", b"/*" + b" " * remaining + b"*/")
    with zipfile.ZipFile(path, "x") as archive:
        for name, data in entries:
            archive.writestr(zipfile.ZipInfo(name), data)
    assert path.stat().st_size == size


def pdf(path, size, image_only):
    offsets = [0]
    with path.open("xb") as out:
        def obj(content):
            index = len(offsets)
            offsets.append(out.tell())
            out.write(f"{index} 0 obj\n".encode())
            out.write(content)
            out.write(b"\nendobj\n")

        def stream(properties, data):
            return f"<<{properties} /Length {len(data)}>>\nstream\n".encode() + data + b"\nendstream"

        out.write(b"%PDF-1.7\n%\xe2\xe3\xcf\xd3\n")
        obj(b"<< /Type /Catalog /Pages 2 0 R >>")
        kids = " ".join(f"{4 + p * 3} 0 R" for p in range(PAGES))
        obj(f"<< /Type /Pages /Count {PAGES} /Kids [{kids}] >>".encode())
        obj(b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>")
        rows = (size - MIB) // ((PAGES - 2) * 2048)
        row = bytes(range(256)) * 8
        pixels = row * rows
        for p in range(1, PAGES + 1):
            index = len(offsets)
            obj(f"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F 3 0 R >> /XObject << /Im {index+2} 0 R >> >> /Contents {index+1} 0 R >>".encode())
            words = "Cobaltneedle" if p == LATE else "Field notes"
            text = b"" if image_only else f"BT /F 18 Tf 50 725 Td (Page {p} {words}) Tj ET\n".encode()
            obj(stream("", text + b"q 400 0 0 400 60 160 cm /Im Do Q"))
            height = 32 if p in (1, LATE) else rows
            obj(stream(f"/Type /XObject /Subtype /Image /ColorSpace /DeviceGray /BitsPerComponent 8 /Width 2048 /Height {height}",
                       row * height if height == 32 else pixels))
        xref = f"xref\n0 {len(offsets)}\n0000000000 65535 f \n".encode() + b"".join(f"{o:010} 00000 n \n".encode() for o in offsets[1:])
        trailer = f"trailer\n<< /Size {len(offsets)} /Root 1 0 R >>\nstartxref\n".encode()
        # A legal whitespace gap before the cross-reference table makes the size exact.
        end = size - len(xref) - len(trailer) - len(b"\n%%EOF\n")
        start = end - len(str(end))
        start = end - len(str(start))
        gap = start - out.tell()
        assert gap >= 0
        out.write(b"\n" * gap)
        out.write(xref + trailer + str(start).encode() + b"\n%%EOF\n")
    assert path.stat().st_size == size


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("directory", type=Path)
    parser.add_argument("sizes", type=int, nargs="*", metavar="MiB")
    parser.add_argument("--boundary-pdfs", action="store_true", help="Also test decimal 2 GB and one byte below 2 GiB")
    args = parser.parse_args()
    if not args.sizes and not args.boundary_pdfs:
        parser.error("Supply sizes or --boundary-pdfs")
    if any(size not in (200, 512, 1024, 2048) for size in args.sizes):
        parser.error("Supported sizes in MiB: 200, 512, 1024 and 2048")
    args.directory.mkdir(parents=True, exist_ok=True)
    for mib in args.sizes:
        size = mib * MIB
        epub(args.directory / f"Atlas-{mib}.epub", size)
        pdf(args.directory / f"Text-{mib}.pdf", size, False)
        if mib in (200, 2048):
            pdf(args.directory / f"Scanned-{mib}.pdf", size, True)
        print(f"Generated and size-checked {mib} MiB fixtures", flush=True)
    if args.boundary_pdfs:
        pdf(args.directory / "Text-2000MB.pdf", 2_000_000_000, False)
        pdf(args.directory / "Text-2GiBminus1.pdf", 2**31 - 1, False)
