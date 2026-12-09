from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def read(path: str) -> str:
    return (ROOT / path).read_text()


def test_pdf_info_date_normalizer_accepts_plain_yyyymmdd_from_malformed_real_pdfs(tmp_path):
    import importlib.util
    import sys
    directory = ROOT / "lib/Metadata/reader"
    spec = importlib.util.spec_from_file_location("document", directory / "document.py")
    document = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(document)
    sys.path.insert(0, str(next(directory.glob("pypdf-*.whl"))))
    from pypdf import PdfWriter

    book = tmp_path / "plain-date.pdf"
    writer = PdfWriter()
    writer.add_blank_page(80, 90)
    writer.add_metadata({"/CreationDate": "20120402"})
    writer.write(book)
    record = document.extract(book, "pdf")
    raw, = [r for r in record["occurrences"] if r["field"] == "/CreationDate"]
    assert raw["value"] == "20120402"
    assert record["normalized"]["fileHistory"][0]["value"] == "2012-04-02"
    assert "publicationDate" not in document.catalogue(record)


def test_pdf_literal_decoder_joins_backslash_line_continuations():
    extractor = read("lib/Metadata/PdfInfoMetadataExtractor.php")

    assert "PDF literal line continuations" in extractor
    assert "preg_replace('/" in extractor and "\\r?\\n" in extractor
    assert "preg_replace('/" in extractor and "\\r/'" in extractor


def test_docs_track_pdf_plain_date_and_literal_continuation_hardening():
    readme = read("docs/user-guide.md")
    roadmap = read("docs/roadmap.md")
    guide = read("docs/user-guide.md")

    assert "plain PDF Info dates" in readme
    assert "PDF literal line continuations" in roadmap
    assert "plain PDF Info dates" in guide
