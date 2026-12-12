from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SERVICE = ROOT / "lib" / "Service" / "ItemService.php"


def method_body(source: str, signature: str, next_signature: str) -> str:
    return source.split(signature, 1)[1].split(next_signature, 1)[0]


def test_q_filter_uses_indexed_exact_title_candidates_before_broad_scan():
    source = SERVICE.with_name("CatalogueQueryService.php").read_text()

    filters = method_body(
        source,
        "private function applyCatalogueFilters(",
        "private function applySmartCollectionFilters",
    )
    candidates = method_body(
        source,
        "private function exactTitleCandidateIds(",
        "private function applyCatalogueFilters",
    )

    assert "$exactTitleItemIds = $this->exactTitleCandidateIds($userId, $query, $window)" in filters
    assert "if ($exactTitleItemIds !== [])" in filters
    assert "expr()->in('i.id'" in filters
    assert "from('library_items', 'exact_title')" in candidates
    assert "eq('exact_title.user_id'" in candidates
    assert "eq('exact_title.title'" in candidates
    assert "LOWER(exact_title.title)" not in candidates
    assert "orderBy(" not in candidates


def test_q_filter_uses_indexed_description_and_path_fallback():
    source = SERVICE.with_name("CatalogueQueryService.php").read_text()
    filters = method_body(
        source,
        "private function applyCatalogueFilters(",
        "private function applySmartCollectionFilters",
    )
    search_document = method_body(
        SERVICE.with_name("ItemDerivedIndex.php").read_text(),
        "private function searchDocumentForRow(array $row): string",
        "public function refreshItemFacetIndex",
    )

    fallback = filters.split("if ($exactTitleItemIds !== [])", 1)[1]
    assert "searchGramCandidateIds" in fallback
    assert "LOWER(i.description)" not in fallback
    assert "LOWER(f.cached_path)" not in fallback
    assert "description" in search_document
    assert "cached_path" in search_document


def test_exact_title_fast_path_only_applies_to_specific_queries():
    source = SERVICE.with_name("CatalogueQueryService.php").read_text()
    candidates = method_body(
        source,
        "private function exactTitleCandidateIds(",
        "private function applyCatalogueFilters",
    )

    assert "mb_strlen($query) < 4" in candidates
    assert "mb_strlen($query) > 255" in candidates
