"""Verify incremental catalogue writes using the same staged-file entry point as PHP."""
import json
from pathlib import Path
import re
import subprocess
import sys

import pytest

READER = Path(__file__).resolve().parents[1] / "lib/Metadata/reader"
sys.path.insert(0, str(next(READER.glob("pypdf-*.whl"))))
from pypdf import PdfReader, PdfWriter
from pypdf.generic import (ArrayObject, DecodedStreamObject, DictionaryObject, NameObject,
                           NullObject, NumberObject, TextStringObject)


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


def form_pdf(path, form, *, indirect=True, annotations=(), root_entries=None):
    writer = PdfWriter()
    page = writer.add_blank_page(80, 90)
    if "/Fields" in form:
        form[NameObject("/Fields")] = writer._add_object(form["/Fields"])
    writer.root_object[NameObject("/AcroForm")] = writer._add_object(form) if indirect else form
    if annotations:
        page[NameObject("/Annots")] = ArrayObject([writer._add_object(a) for a in annotations])
    if root_entries:
        writer.root_object.update(root_entries)
    writer.write(path)


@pytest.mark.parametrize("indirect", [True, False])
def test_unsigned_empty_form_survives_write_and_repeat(tmp_path, indirect):
    path = tmp_path / "empty-form.pdf"
    form = DictionaryObject({NameObject("/Fields"): ArrayObject(), NameObject("/DA"): TextStringObject("/F1 9 Tf")})
    link = DictionaryObject({NameObject("/Subtype"): NameObject("/Link")})
    form_pdf(path, form, indirect=indirect, annotations=[link])
    original = path.read_bytes()
    source = PdfReader(path, strict=True)
    ref = source.root_object.raw_get("/AcroForm")
    first = sync(path, authors=["Current author"])
    assert first["modified"]
    updated = path.read_bytes()
    assert updated.startswith(original)
    pdf = PdfReader(path, strict=True)
    assert pdf.root_object["/AcroForm"]["/Fields"] == []
    assert pdf.root_object["/AcroForm"]["/DA"] == "/F1 9 Tf"
    if indirect:
        assert pdf.root_object.raw_get("/AcroForm").idnum == ref.idnum
    assert pdf.pages[0]["/Annots"][0].get_object()["/Subtype"] == "/Link"
    author = subprocess.check_output(["exiftool", "-s3", "-PDF:Author", str(path)], text=True)
    assert author.strip() == "Current author"
    repeat = sync(path, authors=["Current author"])
    assert not repeat["modified"]
    assert path.read_bytes() == updated


def test_empty_form_dictionary(tmp_path):
    path = tmp_path / "empty-dictionary.pdf"
    form_pdf(path, DictionaryObject())
    first = sync(path, authors=["First author"])
    assert first["modified"]
    assert PdfReader(path, strict=True).root_object["/AcroForm"] == {}


@pytest.mark.parametrize("form_entry,widget,root_key", [
    (("/Fields", ArrayObject([DictionaryObject()])), False, None),
    (("/Fields", NullObject()), False, None),
    (("/XFA", TextStringObject("fixture")), False, None),
    (("/SigFlags", NumberObject(1)), False, None),
    (("/CO", ArrayObject([DictionaryObject()])), False, None),
    (None, True, None),
    (None, False, "/Perms"),
    (None, False, "/DSS"),
])
def test_active_or_ambiguous_forms_stay_protected(tmp_path, form_entry, widget, root_key):
    path = tmp_path / "protected-form.pdf"
    form = DictionaryObject({NameObject("/Fields"): ArrayObject()})
    if form_entry:
        key, value = form_entry
        form[NameObject(key)] = value
    annotations = [DictionaryObject({NameObject("/Subtype"): NameObject("/Widget")})] if widget else []
    form_pdf(path, form, annotations=annotations,
             root_entries={NameObject(root_key): DictionaryObject()} if root_key else {})
    original = path.read_bytes()
    result = subprocess.run([sys.executable, "-I", "-B", str(READER / "sync_pdf.py"), str(path)],
                            input=json.dumps({"values": {"authors": ["New"]}}), capture_output=True, text=True)
    assert result.returncode != 0
    assert json.loads(result.stdout) == {"error": "protected_pdf"}
    assert path.read_bytes() == original


def test_signature_in_an_earlier_revision_stays_protected(tmp_path):
    path = tmp_path / "signature-marker.pdf"
    form_pdf(path, DictionaryObject({NameObject("/Fields"): ArrayObject()}))
    with path.open("ab") as stream:
        stream.write(b"\n% previous signature /ByteRange [0 100 200 300]\n")
    original = path.read_bytes()
    result = subprocess.run([sys.executable, "-I", "-B", str(READER / "sync_pdf.py"), str(path)],
                            input=json.dumps({"values": {"authors": ["New"]}}), capture_output=True, text=True)
    assert json.loads(result.stdout) == {"error": "protected_pdf"}
    assert result.returncode != 0 and path.read_bytes() == original


def test_authoritative_comparison_can_clear_mapped_identifiers(tmp_path):
    path = tmp_path / "identifier-clear.pdf"
    make_pdf(path, False)
    sync(path, identifiers=["opaque-record", "ISBN:9780306406157"])
    patch = {"catalogueWins": True, "values": {"identifiers": []}}
    result = subprocess.run([sys.executable, "-I", "-B", str(READER / "sync_pdf.py"), str(path)],
                            input=json.dumps(patch), capture_output=True, text=True, check=True)
    assert json.loads(result.stdout)["after"]["identifiers"] == ["opaque-record"]
    patch["inspect"] = True
    repeat = subprocess.run([sys.executable, "-I", "-B", str(READER / "sync_pdf.py"), str(path)],
                            input=json.dumps(patch), capture_output=True, text=True, check=True)
    measured = json.loads(repeat.stdout)
    assert measured["modified"] is False
    assert measured["readerBytes"] >= measured["sourceBytes"] == path.stat().st_size


@pytest.mark.parametrize("entry,detail", [
    (("/Fields", ArrayObject([DictionaryObject()])), "pdf_active_form"),
    (("/Fields", NullObject()), "pdf_unknown_form"),
    (("/SigFlags", NumberObject(1)), "pdf_signature"),
])
def test_diagnostics_name_the_pdf_protection(tmp_path, entry, detail):
    path = tmp_path / "diagnose.pdf"
    form = DictionaryObject({NameObject("/Fields"): ArrayObject()})
    form[NameObject(entry[0])] = entry[1]
    form_pdf(path, form)
    result = subprocess.run([sys.executable, "-I", "-B", str(READER / "sync_pdf.py"), str(path)],
                            input=json.dumps({"values": {"publisher": ["Current"]}, "inspect": True, "diagnostics": True}),
                            capture_output=True, text=True)
    assert result.returncode != 0
    assert json.loads(result.stdout) == {"error": "protected_pdf", "detail": detail}
