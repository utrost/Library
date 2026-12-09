"""Fixture-only round trips through the provider writer and production document reader."""
import importlib.util
from pathlib import Path
import subprocess

import pytest

HERE = Path(__file__).resolve().parents[1] / "lib/Metadata/reader"
spec = importlib.util.spec_from_file_location("write_pdf", HERE / "write_pdf.py")
writer = importlib.util.module_from_spec(spec)
spec.loader.exec_module(writer)
from document import extract
from pypdf import PdfReader, PdfWriter
from pypdf.generic import DecodedStreamObject, NameObject

PATCH = {"values": {"title": ["Revised title"], "identifiers": ["ISBN:9780306406157"]},
         "classifications": {"lc_classifications": ["QA"], "dewey_decimal_class": ["001"]},
         "record": {"provider": "loc", "id": "test", "url": "https://lccn.loc.gov/test"}}


def fixture(path, bibliography='{"custom":{"keep":null}}', conflict=False, password=None, signed=False):
    pdf = PdfWriter()
    pdf.add_blank_page(80, 90)
    pdf.add_outline_item(title="Bookmark", page_number=0)
    pdf.add_attachment("example.txt", b"fixture")
    pdf.add_metadata({"/Title": "Other title" if conflict else "Old", "/Producer": "Fixture"})
    data = f'''<rdf:RDF xmlns:rdf="{writer.RDF}" xmlns:dc="{writer.DC}" xmlns:s="{writer.SORTER}">
      <rdf:Description><dc:title><rdf:Alt><rdf:li xml:lang="de">Titel</rdf:li><rdf:li xml:lang="x-default">Old</rdf:li></rdf:Alt></dc:title>
      <s:bibliography>{bibliography}</s:bibliography></rdf:Description></rdf:RDF>'''
    xmp = DecodedStreamObject()
    xmp.set_data(data.encode())
    pdf.root_object[NameObject("/Metadata")] = pdf._add_object(xmp)
    if password:
        pdf.encrypt(password)
    pdf.write(path)
    if signed:
        # A detached historic signature can survive removal of the active form.
        with path.open("ab") as stream:
            stream.write(b"\n% historic /ByteRange [0 10 20 30]\n")


def test_pdf_roundtrip_preserves_document_and_unknown_fields(tmp_path):
    path = tmp_path / "fixture.pdf"
    fixture(path)
    original = path.read_bytes()
    result = writer.write(path, PATCH)
    assert result["before"]["title"] == ["Old"]
    assert path.read_bytes().startswith(original)
    pdf = PdfReader(path)
    assert pdf.metadata.title == "Revised title" and pdf.metadata.producer == "Fixture"
    assert len(pdf.pages) == 1 and pdf.outline[0].title == "Bookmark"
    assert pdf.attachments["example.txt"] == [b"fixture"]
    record = extract(path, "pdf", False)
    bibliography = next(r["json"] for r in record["occurrences"] if "json" in r)
    assert bibliography == {"custom": {"keep": None}, **PATCH["classifications"], "provider_records": [PATCH["record"]]}
    assert "Titel" in pdf.root_object["/Metadata"].get_data().decode()
    writer.write(path, PATCH)
    assert len(next(r["json"] for r in extract(path, "pdf", False)["occurrences"] if "json" in r)["provider_records"]) == 1


def test_xmp_only_writes_preserve_poppler_document_info(tmp_path):
    path = tmp_path / "fixture.pdf"
    fixture(path)
    def info():
        return subprocess.check_output(["pdfinfo", "-custom", path])

    original_info = info()
    assert b"Producer:" in original_info and b"Title:" in original_info
    for publisher in ("First publisher", "Second publisher"):
        previous = path.read_bytes()
        writer.write(path, {**PATCH, "values": {"publisher": [publisher]}})
        assert path.read_bytes().startswith(previous)
        assert info() == original_info


@pytest.mark.parametrize("kwargs", [{"conflict": True}, {"password": "test"}, {"bibliography":"[]"}, {"signed":True}])
def test_declines_unsafe_patch(tmp_path, kwargs):
    path = tmp_path / "fixture.pdf"
    fixture(path, **kwargs)
    original = path.read_bytes()
    with pytest.raises(ValueError):
        writer.write(path, PATCH)
    assert path.read_bytes() == original
