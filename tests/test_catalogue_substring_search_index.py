from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DATABASE = ROOT / "appinfo" / "database.xml"
SERVICE = ROOT / "lib" / "Service" / "ItemService.php"
MIGRATION = ROOT / "lib" / "Migration" / "Version000100Date20260916160000.php"
SMOKE = ROOT / "scripts" / "smoke-catalogue-performance.mjs"
RELEASE_SMOKE = ROOT / "scripts" / "smoke-release-package.sh"


def test_database_declares_catalogue_substring_search_gram_table():
    schema = DATABASE.read_text()

    assert "*dbprefix*library_item_search_grams" in schema
    table = schema.split("<name>*dbprefix*library_item_search_grams</name>", 1)[1].split("</table>", 1)[0]
    for field in ["id", "user_id", "item_id", "gram"]:
        assert f"<name>{field}</name>" in table
    lookup = table.split("<name>library_search_grams_lookup</name>", 1)[1].split("</index>", 1)[0]
    assert "<name>user_id</name>" in lookup
    assert "<name>gram</name>" in lookup
    assert "<name>item_id</name>" in lookup
    unique = table.split("<name>library_search_grams_item_unique</name>", 1)[1].split("</index>", 1)[0]
    assert "<unique>true</unique>" in unique
    assert "<name>item_id</name>" in unique
    assert "<name>gram</name>" in unique


def test_migration_creates_search_gram_table_without_install_time_backfill():
    migration = MIGRATION.read_text()
    release_smoke = RELEASE_SMOKE.read_text()

    assert "createTable('library_item_search_grams')" in migration
    assert "library_search_grams_lookup" in migration
    assert "library_search_grams_item_unique" in migration
    assert "postSchemaChange" in migration
    assert "schema-only" in migration
    assert "backfillSearchGrams" not in migration
    assert "insertSearchGramRows" not in migration
    assert "INSERT IGNORE INTO" not in migration
    assert "Version000100Date20260916160000.php" in release_smoke


def test_q_filter_uses_search_gram_candidates_not_broad_lower_like_scan():
    service = SERVICE.with_name("CatalogueQueryService.php").read_text()
    filters = service.split("private function applyCatalogueFilters", 1)[1].split("private function applySmartCollectionFilters", 1)[0]

    assert "$searchGrams = $this->searchGramsForQuery($query)" in filters
    assert "$this->searchGramCandidateIds($userId, $searchGrams, $window, $grouped)" in filters
    assert "$qb->expr()->in('i.id', $qb->createNamedParameter($searchGramItemIds" in filters
    # The dedicated title/description scope uses a gram-bounded text check.
    # The broad catalogue search still must not scan description with LIKE.
    assert "if (($filters['searchScope'] ?? '') === 'title_description')" in filters
    assert "$this->searchGramCandidateSubquery($qb, $userId, $grams, true)" in filters
    title_scope = filters.split("if (($filters['searchScope'] ?? '') === 'title_description')", 1)[1].split("$exactTitleItemIds =", 1)[0]
    assert "$candidates = $this->searchGramCandidateIds($userId, $grams, $window, true)" in title_scope
    assert "count($candidates) <= self::SEARCH_GRAM_INLINE_CANDIDATE_LIMIT" in title_scope
    assert "$qb->createNamedParameter($candidates, IQueryBuilder::PARAM_INT_ARRAY)" in title_scope
    broad = filters.split("$exactTitleItemIds =", 1)[1]
    assert "LOWER(i.description)" not in broad
    assert "LOWER(f.cached_path)" not in filters
    assert "%' . $this->escapeLikeParameter($query) . '%" not in filters
    assert "IdentifierService::normalizeSearchQuery($query)" in filters


def test_item_writes_refresh_substring_search_index():
    service = SERVICE.read_text()

    indexes = SERVICE.with_name("ItemDerivedIndex.php").read_text()
    grams = SERVICE.with_name("ItemSearchGrams.php").read_text()
    assert "public function refreshItemSearchIndex(string $userId, int $itemId, ?array $sourceRow = null, bool $invalidate = true, bool $notifyDuplicates = true): void" in indexes
    assert "private function searchDocumentForRow(array $row): string" in indexes
    assert "public static function forText(string $text): array" in grams
    assert "$this->indexes->refreshItemSearchIndex($userId, $itemId);" in service
    assert "delete('library_item_search_grams')" in indexes
    assert "INSERT INTO " in indexes
    assert "array_chunk(ItemSearchGrams::forText" in indexes


def test_performance_smoke_covers_representative_substring_query():
    smoke = SMOKE.read_text()

    assert "['substring', discovered.qSubstring]" in smoke
    assert "catalogue_search_${name}_median_seconds" in smoke
    assert "catalogue_search_${name}_slowest_seconds" in smoke
    assert "labor" in smoke
    assert "qSubstring" in smoke
