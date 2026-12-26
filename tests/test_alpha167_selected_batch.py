from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


def read(path: str) -> str:
    return (ROOT / path).read_text()


def test_batch_ui_is_selection_gated_and_posts_explicit_ids():
    app = read("src/App.vue")
    assert 'showCatalogueActions && selectedBatchAction && (selectedItemIds.length || selectedBatchAction ===' in app
    assert 'aria-live="polite"' in app
    assert 'type="checkbox"' in app
    assert 'selectVisibleItems' in app
    assert '@click="clearCatalogueSelection"' in app
