from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_styles_cover_collapsible_catalogue_panels():
    css = (ROOT / "css" / "style.css").read_text()
    vue = (ROOT / "src" / "App.vue").read_text()

    assert ".library-filter-panel" in css
    assert ".library-filter-panel-summary" in css
    assert "library-workspace-panel--browse" in vue
    assert "library-catalogue-workspace" in vue
