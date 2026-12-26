from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


def test_browser_smoke_proves_batch_apply_and_restore_with_compact_publication_field():
    smoke = (ROOT / "scripts" / "smoke-browser-page.mjs").read_text()
    mutation = smoke.split("const originalPublication", 1)[1].split(
        "const quickFilterResult", 1
    )[0]

    assert "bulkEditField: 'publication'" in mutation
    assert "changedItem?.publication === smokePublication" in mutation
    assert "(restoredItem?.publication || '') === originalPublication" in mutation
    assert "bulkEditField: 'subtitle'" not in mutation
    assert "changedItem?.subtitle" not in mutation
    assert "restoredItem?.subtitle" not in mutation
    assert "bulkEditField: 'language'" in smoke
