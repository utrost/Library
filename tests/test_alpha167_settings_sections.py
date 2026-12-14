from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SETTINGS = (ROOT / "templates/settings-personal.php").read_text()
PERSONAL = (ROOT / "lib/Settings/Personal.php").read_text()


def test_settings_default_is_bounded_and_exposes_task_navigation():
    assert "listFiles($this->userId)" not in PERSONAL
    assert "fileStatusCounts($this->userId)" in PERSONAL
    assert "library-index-row" not in SETTINGS
    for target in ("library-scan-settings", "library-settings-roots-heading", "library-reading-apps",
                   "library-settings-metadata-heading", "library-settings-portability-heading", "library-indexed-files-heading"):
        assert f'href="#{target}"' in SETTINGS
    assert SETTINGS.index('id="library-scan-settings"') < SETTINGS.index('id="library-settings-roots-heading"')


def test_scan_progress_remains_visible_and_history_is_collapsed():
    assert "library-scan-progress" in SETTINGS
    assert '<details class="library-scan-history"' in SETTINGS
    assert '<details class="library-scan-history" open' not in SETTINGS
