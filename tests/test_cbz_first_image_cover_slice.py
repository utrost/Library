from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_cover_controller_extracts_first_cbz_image_before_placeholder():
    controller = (ROOT / "lib" / "Controller" / "CoverController.php").read_text()
    assert "use ZipArchive;" in controller
    assert "extractCbzFirstImageCover" in controller
    assert "isCbzFile" in controller
    assert "first-image cover" in controller
    reader = (ROOT / "lib" / "Service" / "ArchiveCoverService.php").read_text()
    assert "cbzFirstImage($file)" in controller
    assert "readZipEntryBounded" in reader
    assert "MAX_EXTRACTED_BYTES" in reader


def test_cover_controller_prefers_preview_then_cbz_first_image_then_svg_placeholder():
    controller = (ROOT / "lib" / "Controller" / "CoverController.php").read_text()
    preview_pos = controller.index("getPreview(")
    cbz_pos = controller.index("extractCbzFirstImageCover", preview_pos)
    placeholder_pos = controller.index("placeholderResponse($this->coverInitials", cbz_pos)
    assert preview_pos < cbz_pos < placeholder_pos
    assert "return $cbzCover" in controller


def test_docs_name_cbz_first_image_cover_slice():
    roadmap = (ROOT / "docs" / "roadmap.md").read_text()
    assert "CBZ first-image covers" in roadmap
    assert "first-image cover extraction" in roadmap
    readme = (ROOT / "docs" / "user-guide.md").read_text()
    assert "CBZ first-image covers" in readme
