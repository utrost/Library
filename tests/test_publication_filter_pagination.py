from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_page_controller_pagination_preserves_publication_filter(catalogue_navigation):
    controller = (ROOT / "lib" / "Controller" / "PageController.php").read_text()

    assert "'publication' => trim((string)$request->getParam('publication', ''))" in (ROOT / "lib/Http/CatalogueFilterRequest.php").read_text()
    pagination_method = catalogue_navigation["next"]
    for param in ["publication", "year", "creator", "scannerConflicts", "starred", "recentlyOpened", "needsMetadata", "coverReview", "noCreator", "noPublication", "weakMetadata", "unreviewedImports", "sort"]:
        assert param in pagination_method
    assert pagination_method["publication"] == "Series"


def test_smoke_requires_publication_filter_pagination_marker():
    smoke = (ROOT / "scripts" / "smoke-vue-page.mjs").read_text()

    assert "publication_filter_pagination_preserved" in smoke
    assert "publication=__library_smoke_publication__" in smoke
