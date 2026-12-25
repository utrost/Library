from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_page_controller_accepts_year_filter_and_provides_year_facets(catalogue_navigation):
    page = (ROOT / "lib" / "Controller" / "PageController.php").read_text()

    assert "'year' => trim((string)$request->getParam('year', ''))" in (ROOT / "lib/Http/CatalogueFilterRequest.php").read_text()
    assert "'publicationYears' => $catalogue['facets']['publicationYears']" in page
    assert "'publicationYears' => []" in page
    assert catalogue_navigation["next"]["year"] == "2000"


def test_item_service_filters_and_facets_by_publication_year_prefix():
    service = (ROOT / "lib" / "Service" / "CatalogueQueryService.php").read_text()

    assert "year?:string" in service
    assert "publicationYears:array<int, string>" in service
    assert "'publicationYears' => $this->publicationYearFacetValues($userId, $facetFilters['publicationYears'])" in service
    assert "private function publicationYearFacetValues(string $userId, array $filters): array" in service
    assert "$year = trim((string)($filters['year'] ?? ''));" in service
    assert "LIKE", "Expected year filter to use publication_date prefix matching for YYYY / YYYY-MM / YYYY-MM-DD values"
    assert "i.publication_date" in service
    assert "$year . '%'" in service


def test_vue_catalogue_exposes_publication_year_filter():
    vue = (ROOT / "src" / "App.vue").read_text()

    assert "const publicationYears = computed(() => catalogueState.publicationYears || [])" in vue
    assert "year: catalogueState.activeFilters?.year || ''" in vue
    assert "Publication year" in vue
    fields = (ROOT / "lib/Service/catalogue-filter-fields.json").read_text()
    assert '"year": ["Publication year", "year"]' in fields
    assert "year: 'years'" in vue


def test_smoke_requires_publication_year_contract():
    smoke = (ROOT / "scripts" / "smoke-vue-page.mjs").read_text()

    assert "state_has_publication_years" in smoke
    assert "source_has_publication_year_filter" in smoke
    assert "Publication year" in smoke
    assert "yearSuggestionsUrl" in smoke
    assert "rule-field" in smoke


def test_docs_describe_year_browsing_as_read_only_discovery():
    roadmap = (ROOT / "docs" / "roadmap.md").read_text()
    guide = (ROOT / "docs" / "user-guide.md").read_text()

    assert "publication year filter has landed" in roadmap.lower()
    assert "filter by publication year" in guide.lower()
    assert "read-only discovery" in guide.lower()
