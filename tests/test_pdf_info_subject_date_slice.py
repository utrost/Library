from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_pdf_info_extractor_maps_subject_to_subtitle_without_reclassifying_pdf():
    service = (ROOT / "lib" / "Metadata" / "PdfInfoMetadataExtractor.php").read_text()

    assert "extractPdfInfoString($content, 'Subject')" in service
    assert "metadata['subtitle'] = $subject" in service
    assert "'publicationType' => 'other'" in service
    assert "PDF subject maps to Library subtitle" in service


def test_pdf_file_dates_are_never_used_as_publication_dates():
    service = (ROOT / "lib" / "Metadata" / "PdfInfoMetadataExtractor.php").read_text()
    assert "extractPdfInfoDate(" not in service


def test_pdf_info_extractor_does_not_promote_software_or_keywords_as_publication_truth():
    service = (ROOT / "lib" / "Metadata" / "PdfInfoMetadataExtractor.php").read_text()

    assert "Creator/Producer/Keywords stay out of the canonical publication item" in service
    assert "extractPdfInfoString($content, 'Creator')" not in service
    assert "extractPdfInfoString($content, 'Producer')" not in service
    assert "metadata['publisher'] = $producer" not in service
    assert "metadata['creators'] = $creator" not in service
