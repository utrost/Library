"""Exercise the PDF staging writer used by both subject entry points."""
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "lib/Metadata/reader"))
from sync_pdf import review
from pypdf import PdfWriter


def test_replace_only_the_recorded_subject(tmp_path):
    path = tmp_path / "subjects.pdf"
    pdf = PdfWriter()
    pdf.add_blank_page(80, 90)
    pdf.write(path)
    review(path, {"subjects": ["Book-specific subject", "OLD"]})
    delta = {"remove": ["Old"], "add": ["New"], "requireRemoved": True}
    result = review(path, {"subjects": ["New"]}, subject_delta=delta)
    assert result["after"]["subjects"] == ["Book-specific subject", "New"]
    original = path.read_bytes()
    assert not review(path, {"subjects": ["New"]}, subject_delta=delta)["modified"]
    missing = {"remove": ["Absent"], "add": ["Different"], "requireRemoved": True}
    assert not review(path, {"subjects": ["Different"]}, subject_delta=missing)["modified"]
    assert path.read_bytes() == original
