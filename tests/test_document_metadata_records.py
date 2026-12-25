"""Small synthetic cases. Exact personal books are exercised via the private reference checker."""

import importlib.util
import zipfile
from pathlib import Path

MODULE = Path(__file__).resolve().parents[1] / "lib/Metadata/reader/document.py"
spec = importlib.util.spec_from_file_location("document", MODULE)
reader = importlib.util.module_from_spec(spec)
spec.loader.exec_module(reader)


def test_xmp_aliases_qualifiers_duplicates_null_json_and_independent_errors():
    record = {"occurrences": []}
    source = {"kind": "documentXmp", "object": "7 0 R"}
    data = f'''<r:RDF xmlns:r="{reader.RDF}" xmlns:d="{reader.DC}" xmlns:b="{reader.SORTER}">
      <r:Description d:rights="example">
        <d:title><r:Alt><r:li xml:lang="de">Titel</r:li></r:Alt></d:title>
        <d:subject><r:Bag><r:li>one, two</r:li><r:li>one, two</r:li></r:Bag></d:subject>
        <b:bibliography>invalid</b:bibliography>
      </r:Description><r:Description><b:bibliography>{{"lc_classifications":["QA"], "extra":null}}</b:bibliography></r:Description>
    </r:RDF>'''.encode()
    reader.xmp(record, data, source)
    attr, title, subject, bad, good = record["occurrences"]
    assert attr["serialization"] == "attribute"
    assert title["value"]["items"][0]["qualifiers"] == {
        "{" + reader.XML + "}lang": "de"
    }
    assert subject["value"]["items"] == [{"value": "one, two", "qualifiers": {}}] * 2
    assert bad["value"] == "invalid" and bad["parseError"]
    assert good["description"] == 1 and good["json"]["extra"] is None
    assert reader.normalized(record)["classifications"] == [
        {"value": "LCC: QA", "occurrences": [4]}
    ]


def test_epub_multiple_rootfiles_forward_ref_and_missing_target(tmp_path):
    path = tmp_path / "sample.epub"
    with zipfile.ZipFile(path, "w") as archive:
        archive.writestr(
            "META-INF/container.xml",
            f'<container xmlns="{reader.CONTAINER}"><rootfiles><rootfile full-path="a.opf"/><rootfile full-path="b.opf"/></rootfiles></container>',
        )
        for name in ("a", "b"):
            archive.writestr(
                name + ".opf",
                f'''<package xmlns="{reader.OPF}" xmlns:d="{reader.DC}" version="1.0" unique-identifier="uid">
            <metadata><meta refines="#x" property="role">aut</meta><meta refines="#absent" property="role">edt</meta>
            <d:title>{name}</d:title><d:creator id="x">A, B</d:creator><d:identifier id="uid">001</d:identifier>
            <d:date>2001-02</d:date></metadata></package>''',
            )
    record = reader.extract(path, "epub")
    assert len(record["packages"]) == 2 and len(record["occurrences"]) == 12
    first, second = record["packages"]
    assert first["normalized"]["publicationDate"][0]["value"] == "2001-02"
    assert (
        first["normalized"]["title"][0]["value"] == "a"
        and second["normalized"]["title"][0]["value"] == "b"
    )
    assert record["occurrences"][0]["target"]["occurrence"] == 3
    assert record["occurrences"][1]["target"] is None
    assert (
        record["occurrences"][first["primaryIdentifier"]["occurrence"]]["value"]
        == "001"
    )


def test_file_dates_preserve_offset_and_precision():
    assert reader.pdf_history_date("D:2007") == "2007"
    assert reader.pdf_history_date("D:200703") == "2007-03"
    assert (
        reader.pdf_history_date("D:20170425194824+01'00'")
        == "2017-04-25T19:48:24+01:00"
    )


def test_pdf_info_and_xmp_fail_independently(tmp_path):
    import sys

    sys.path.insert(0, str(next(MODULE.parent.glob("pypdf-*.whl"))))
    from pypdf import PdfWriter
    from pypdf.generic import (
        DecodedStreamObject,
        NameObject,
        NullObject,
        TextStringObject,
    )

    writer = PdfWriter()
    writer.add_blank_page(72, 72)
    writer.add_metadata(
        {"/Title": "Dictionary title", "/ModDate": "D:20120402112233+02'30'"}
    )
    info = writer._info
    info[NameObject("/Trapped")] = NullObject()
    info[NameObject("/Custom")] = TextStringObject("0017")
    packet = DecodedStreamObject()
    packet.set_data(b"<malformed>")
    writer.root_object[NameObject("/Metadata")] = writer._add_object(packet)
    path = tmp_path / "source.pdf"
    writer.write(path)
    record = reader.extract(path, "pdf")
    assert record["physicalPages"] == 1
    assert [r["value"] for r in record["occurrences"] if r["field"] == "/Trapped"] == [
        None
    ]
    assert (
        record["normalized"]["fileHistory"][0]["value"] == "2012-04-02T11:22:33+02:30"
    )
    assert reader.catalogue(record) == {"title": "Dictionary title"}
    assert [e["source"] for e in record["errors"]] == ["xmp"]


def test_calibre_series_uses_qualified_rdf_value_and_index(tmp_path, monkeypatch):
    monkeypatch.syspath_prepend(str(MODULE.parent))
    from sync_pdf import review
    from pypdf import PdfWriter
    from pypdf.generic import DecodedStreamObject, NameObject

    def edition(name, series_xml):
        data = f'''<r:RDF xmlns:r="{reader.RDF}" xmlns:c="{reader.CALIBRE}"
            xmlns:i="{reader.CALIBRE_SERIES_INDEX}">
          <r:Description>{series_xml}</r:Description>
        </r:RDF>'''.encode()
        writer = PdfWriter()
        writer.add_blank_page(80, 90)
        packet = DecodedStreamObject()
        packet.set_data(data)
        writer.root_object[NameObject("/Metadata")] = writer._add_object(packet)
        path = tmp_path / name
        writer.write(path)
        return path

    resource = """<c:series r:parseType="Resource">
        <r:value>Field Notes</r:value>
        <i:series_index>2.5</i:series_index>
      </c:series>"""
    qualified = edition("qualified.pdf", resource)
    record = reader.extract(qualified, "pdf")
    assert reader.catalogue(record) == {"series": "Field Notes", "seriesNumber": "2.5"}
    assert any("<i:series_index>2.5</i:series_index>" in row.get("xml", "")
               for row in record["occurrences"])
    result = review(qualified, {"seriesNumber": ["4"]})
    assert result["before"]["seriesNumber"] == ["2.5"]
    assert reader.catalogue(reader.extract(qualified, "pdf")) == {"series": "Field Notes", "seriesNumber": "4"}

    scalar = edition("scalar.pdf", "<c:series>Field Notes</c:series><c:series_index>3</c:series_index>")
    assert reader.catalogue(reader.extract(scalar, "pdf")) == {"series": "Field Notes", "seriesNumber": "3"}
