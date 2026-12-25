from release_metadata import CURRENT_ASSET_BASENAME
from pathlib import Path


ROOT = Path(__file__).parents[1]


def test_failed_catalogue_star_feedback_keeps_the_overlay_visible():
    css = (ROOT / "css" / "style.css").read_text(encoding="utf-8")
    assert ".library-cover-star-form:has(.library-star-feedback:not([hidden]))" in css


def test_alpha_155_controller_serves_the_versioned_race_hardened_assets():
    controller = (ROOT / "lib" / "Controller" / "PageController.php").read_text(encoding="utf-8")
    assert f"library-main-{CURRENT_ASSET_BASENAME}" in (ROOT / "lib/Service/FrontendAssets.php").read_text()
    assert f"library-vue-{CURRENT_ASSET_BASENAME}" in (ROOT / "lib/Service/FrontendAssets.php").read_text()
