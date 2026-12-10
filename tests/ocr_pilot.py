"""Check the synthetic source set and, optionally, the searchable PDFs returned by the Mac."""
import argparse
from pathlib import Path
import sys
import tempfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "lib/Metadata/reader"))
from ocr_quality import inspect, sample_pages
from pypdf import PdfReader, PdfWriter

EXPECTED = {
    "digital-control": "looks_usable",
    "english-scan": "needs_ocr",
    "german-scan": "needs_ocr",
    "bilingual": "needs_ocr",
    "mixed-pages": "needs_review",
    "bad-text-layer": "needs_ocr",
    "columns-footnotes": "needs_ocr",
    "enriched-scan": "needs_ocr",
    "illustrations": "needs_review",
    "sparse-divider": "needs_review",
}


def run(source, returned):
    assert sample_pages(301) == [0, 38, 75, 112, 150, 188, 225, 262, 300]
    for name, expected in EXPECTED.items():
        path = source / (name + ".pdf")
        before = inspect(path, detailed=True)
        assert before["quality"] == expected, (name, before["quality"])
        assert [row["page"] for row in before["samples"]] == [1, 2, 3]
        if returned is None:
            continue
        result = returned / path.name
        after = inspect(result, detailed=True)
        assert after["pages"] == before["pages"] == 3
        expected_return = "needs_review" if name in {"illustrations", "sparse-divider"} else "looks_usable"
        assert after["quality"] == expected_return, (name, after["quality"])
        text = " ".join(PdfReader(result).pages[1].extract_text().split())
        if name == "columns-footnotes":
            assert text.index("Column 1, passage 4") < text.index("Column 2, passage 1")
            assert "1. See the silver gates." in text
        if name == "bilingual":
            assert "Über sieben Brücken" in text and "a footnote" in text.lower()
        if name == "bad-text-layer":
            assert "seven silver gates" in text and "(cid:" not in text
        if name == "enriched-scan":
            # Other export profiles may preserve more. Report the observed differences.
            removed = sorted(before["fields"].keys() - after["fields"].keys())
            print("Enriched return missing:", ", ".join(removed))
    with tempfile.TemporaryDirectory() as work:
        writer = PdfWriter(clone_from=source / "digital-control.pdf")
        writer.encrypt("fixture-only")
        path = Path(work) / "protected.pdf"
        writer.write(path)
        try:
            inspect(path)
        except ValueError as exc:
            assert str(exc) == "encrypted_pdf"
        else:
            raise AssertionError("Encrypted source accepted")
    print(f"Verified {len(EXPECTED)} sources" + (" and ten actual returns" if returned else ""))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("sources", type=Path)
    parser.add_argument("returns", type=Path, nargs="?")
    args = parser.parse_args()
    run(args.sources, args.returns)
