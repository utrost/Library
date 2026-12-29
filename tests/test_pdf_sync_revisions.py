"""Verify incremental catalogue writes using the same staged-file entry point as PHP."""
import json
from pathlib import Path
import re
import subprocess
import sys

READER = Path(__file__).resolve().parents[1] / "lib/Metadata/reader"
sys.path.insert(0, str(next(READER.glob("pypdf-*.whl"))))
from pypdf import PdfReader, PdfWriter
from pypdf.generic import DecodedStreamObject, NameObject


def sync(path, **fields):
    result = subprocess.run(
        [sys.executable, "-I", "-B", str(READER / "sync_pdf.py"), str(path)],
        input=json.dumps({"values": fields}), capture_output=True, text=True,
    )
    assert result.returncode == 0, (result.stdout, result.stderr)
    return json.loads(result.stdout)


def make_pdf(path, with_xmp):
    writer = PdfWriter()
    writer.add_blank_page(80, 90)
    writer.add_metadata({"/Author": "First", "/EBX_PUBLISHER": "First Press"})
    if with_xmp:
        packet = DecodedStreamObject()
        packet.set_data(b'<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" '
                        b'xmlns:dc="http://purl.org/dc/elements/1.1/"><rdf:Description>'
                        b'<dc:creator><rdf:Seq><rdf:li>First</rdf:li></rdf:Seq></dc:creator>'
                        b'<dc:publisher><rdf:Bag><rdf:li>First Press</rdf:li></rdf:Bag></dc:publisher>'
                        b'</rdf:Description></rdf:RDF>')
        packet.update({NameObject("/Type"): NameObject("/Metadata"),
                       NameObject("/Subtype"): NameObject("/XML")})
        writer.root_object[NameObject("/Metadata")] = writer._add_object(packet)
    writer.write(path)


def test_independent_reader_sees_only_current_credits(tmp_path):
    path = tmp_path / "credits.pdf"
    make_pdf(path, with_xmp=True)
    original = path.read_bytes()
    for author in ("Second", "Third"):
        fields = {"authors": [author], "publisher": [f"{author} Press"]}
        assert sync(path, **fields)["modified"]
        pdf = PdfReader(path, strict=True)
        assert pdf.metadata.author == author
        assert pdf.metadata["/EBX_PUBLISHER"] == f"{author} Press"
        assert len(pdf.pages) == 1
        for tag, expected in (("PDF:Author", author), ("PDF:EBX_PUBLISHER", f"{author} Press"),
                              ("XMP-dc:Creator", author),
                              ("XMP-dc:Publisher", f"{author} Press")):
            values = subprocess.check_output(
                ["exiftool", "-a", "-s3", f"-{tag}", str(path)], text=True,
            ).splitlines()
            assert values == [expected], (tag, values)
        updated = path.read_bytes()
        assert updated.startswith(original)
        assert not sync(path, **fields)["modified"]
        assert path.read_bytes() == updated
        original = updated


def test_allocate_missing_xmp_above_all_known_objects(tmp_path):
    path = tmp_path / "short-size.pdf"
    make_pdf(path, with_xmp=False)
    original = path.read_bytes()
    original, changes = re.subn(rb"/Size \d+", b"/Size 2", original)
    assert changes == 1
    path.write_bytes(original)
    source = PdfReader(path, strict=True)
    highest = max(source.xref[0])
    assert sync(path, authors=["Corrected"])["modified"]
    pdf = PdfReader(path, strict=True)
    assert pdf.root_object.raw_get("/Metadata").idnum > highest
    assert pdf.metadata.author == "Corrected"
    assert pdf.pages[0].mediabox.width == 80
    assert path.read_bytes().startswith(original)


def test_existing_info_generation_and_unedited_entries_survive(tmp_path):
    path = tmp_path / "generation.pdf"
    make_pdf(path, with_xmp=False)
    pdf = PdfReader(path, strict=True)
    info_id = pdf.trailer.raw_get("/Info").idnum
    offset = pdf.xref[0][info_id]
    # The fixture writer emits generation zero. Give Info generation one
    # without changing any byte offsets, including the xref position.
    original = path.read_bytes()
    for old, new in ((f"{info_id} 0 obj", f"{info_id} 1 obj"),
                     (f"/Info {info_id} 0 R", f"/Info {info_id} 1 R"),
                     (f"{offset:010d} 00000 n", f"{offset:010d} 00001 n")):
        assert original.count(old.encode()) == 1
        original = original.replace(old.encode(), new.encode())
    path.write_bytes(original)
    sync(path, authors=["Current"])
    updated = PdfReader(path, strict=True)
    ref = updated.trailer.raw_get("/Info")
    assert (ref.idnum, ref.generation) == (info_id, 1)
    assert updated.metadata.author == "Current"
    assert updated.metadata["/EBX_PUBLISHER"] == "First Press"


def test_encrypted_pdf_is_rejected_without_writing(tmp_path):
    path = tmp_path / "protected.pdf"
    writer = PdfWriter()
    writer.add_blank_page(80, 90)
    writer.encrypt("fixture")
    writer.write(path)
    original = path.read_bytes()
    result = subprocess.run(
        [sys.executable, "-I", "-B", str(READER / "sync_pdf.py"), str(path)],
        input=json.dumps({"values": {"authors": ["New"]}}), capture_output=True, text=True,
    )
    assert result.returncode != 0
    assert json.loads(result.stdout) == {"error": "protected_pdf"}
    assert path.read_bytes() == original
