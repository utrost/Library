from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_catalogue_accepts_smart_collection_query_parameters():
    page = (ROOT / "lib" / "Controller" / "PageController.php").read_text()
    service = (ROOT / "lib" / "Service" / "CatalogueQueryService.php").read_text()
    cover = (ROOT / "lib" / "Controller" / "CoverController.php").read_text()
    tag = (ROOT / "lib" / "Controller" / "TagController.php").read_text()

    for param in ["needsMetadata", "coverReview", "noCreator", "noPublication", "weakMetadata", "unreviewedImports"]:
        assert f"'{param}' => ReviewQueryPolicy::normalizeReviewValue('{param}', $request->getParam('{param}', ''), $invalidReviewKeys)" in (ROOT / "lib/Http/CatalogueFilterRequest.php").read_text()
        assert param in service
        assert "CatalogueFilterRequest::fromRequest" in cover
        assert "CatalogueFilterRequest::fromRequest" in tag

    assert "applySmartCollectionFilters" in service
    assert "metadata_source" in service
    assert "filename-pattern" in (ROOT / "lib" / "Service" / "ItemService.php").read_text()
    assert "i.creators" in service
    assert "i.publication" in service
    assert "cover_override" in service


def test_smoke_and_docs_track_built_in_useful_views():
    smoke = (ROOT / "scripts" / "smoke-vue-page.mjs").read_text()
    readme = (ROOT / "docs" / "user-guide.md").read_text()
    guide = (ROOT / "docs" / "user-guide.md").read_text()
    roadmap = (ROOT / "docs" / "roadmap.md").read_text()
    feature_list = (ROOT / "docs" / "usefulness-and-ux-feature-list.md").read_text()

    assert "source_has_calm_catalogue" in smoke
    assert "built-in useful views" in readme.lower()
    assert "Useful views" in guide
    assert "built-in useful views" in roadmap.lower()
    assert "built-in smart-collection dashboard" in feature_list
    assert "implemented for the in-app smart-collection feature set" in feature_list
    assert "user-defined saved views are implemented" in feature_list
    assert "count badge" in feature_list
