from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_vue_catalogue_has_compact_interactive_quick_filters(catalogue_ui):
    app = (ROOT / "src" / "App.vue").read_text()

    assert "library-quick-filter-bar" in app
    assert "Catalogue toolbar" in catalogue_ui["desktop"]
    assert "submitFiltersNow" in app
    assert "scheduleFilterSubmit" not in app
    assert "@input=\"scheduleFilterSubmit\"" not in app
    assert 'data-library-quick-search type="search" name="q"' in app
    builder = (ROOT / "src/components/CatalogueFilterBuilder.vue").read_text()
    assert "type: publicationTypes.value" in app
    assert '@change="!multiple.includes(row.op) && apply(row)"' in builder
    assert '@apply="applyRuleGroup"' in app
    assert 'name="workflowStatus"' in catalogue_ui["desktop"]
    assert "name=\"q\"" in app
    assert 'name="sort"' in catalogue_ui["desktop"]
    assert 'data-library-control="view"' in catalogue_ui["desktop"]
    assert "Clear all" in app
    assert '@click="applyDrafts"' in builder
    assert "Apply filters" in builder


def test_filter_css_preserves_catalogue_area_with_compact_responsive_controls():
    css = (ROOT / "css" / "style.css").read_text()

    assert ".library-quick-filter-bar" in css
    assert ".library-quick-search-row" in css
    assert ".library-quick-filter-options" in css
    assert "grid-template-columns: repeat(3, minmax(110px, auto)) auto auto" in css
    assert ".library-filter-panel[open]" in css
    assert "@media (max-width: 760px)" in css


def test_browser_smoke_tracks_interactive_filter_markers():
    smoke = (ROOT / "scripts" / "smoke-browser-page.mjs").read_text()

    assert "browser_quick_filter_bar" in smoke
    assert "browser_quick_filter_auto_submit" in smoke
    assert "browser_quick_filter_controls" in smoke
