from pathlib import Path
import re


ROOT = Path(__file__).resolve().parents[1]


def test_type_is_eager_and_publisher_filter_remains_exact_without_eager_facet():
    service = (ROOT / "lib" / "Service" / "CatalogueQueryService.php").read_text()

    assert "'publicationTypes' => ['type']" in service
    assert "'publishers' => ['publisher']" in service
    assert "'publicationTypes' => $this->distinctCatalogueValues" in service
    assert "'i.publication_type'" in service
    facets = service.split("private function catalogueFacets", 1)[1].split("private function facetFiltersFor", 1)[0]
    assert "'publishers' => []" in facets
    assert "distinctCatalogueValues($userId, $facetFilters['publishers']" not in facets
    assert "'i.publisher'" in service
    assert "$filters['publisher']" in service
    assert "'i.publisher', $qb->createNamedParameter($values, IQueryBuilder::PARAM_STR_ARRAY)" in (ROOT / "lib/Service/CatalogueRulePredicates.php").read_text()


def test_dropdown_facets_are_declared_in_one_exclusion_map(catalogue_ui):
    service = (ROOT / "lib" / "Service" / "CatalogueQueryService.php").read_text()
    vue = (ROOT / "src" / "App.vue").read_text()
    match = re.search(
        r"private const FACET_FILTER_EXCLUSIONS = \[(.*?)\n    \];",
        service,
        re.DOTALL,
    )
    assert match is not None
    declarations = match.group(1)

    expected = {
        "publicationTypes": "type",
        "publishers": "publisher",
        "publications": "publication",
        "publicationYears": "year",
        "creators": "creator",
        "formats": "format",
        "shelves": "shelf",
        "scanStatuses": "status",
        "workflowStatuses": "workflowStatus",
        "subjects": "subject",
        "classifications": "classification",
    }
    for facet, filter_key in expected.items():
        assert f"'{facet}' => ['{filter_key}']" in declarations

    # Every select populated by a server-backed collection must declare which
    # active filter it excludes when rebuilding its own options.
    dropdown_facets = re.findall(
        r'<select name="(workflowStatus)"', catalogue_ui["desktop"],
    )
    assert dropdown_facets
    for filter_key in dropdown_facets:
        facet = "workflowStatuses"
        assert f"'{facet}' => ['{filter_key}']" in declarations

    facets = service.split("private function catalogueFacets", 1)[1].split(
        "public function publicationIssueContext", 1
    )[0]
    assert "facetFiltersFor($filters)" in facets
    assert "$shelfFilters =" not in facets


def test_controller_exposes_type_and_publisher_facets_and_filter():
    controller = (ROOT / "lib" / "Controller" / "PageController.php").read_text()
    catalogue = controller.split("private function buildCatalogueState", 1)[1].split(
        "private function enrichItemsForVue", 1
    )[0]

    assert "'publisher' => trim((string)$request->getParam('publisher', ''))" in (ROOT / "lib/Http/CatalogueFilterRequest.php").read_text()
    assert "'publicationTypes' => []" in catalogue
    assert "'publishers' => []" in catalogue
    assert "'publicationTypes' => $catalogue['facets']['publicationTypes']" in catalogue
    assert "'publishers' => $catalogue['facets']['publishers']" not in catalogue


def test_vue_uses_ajax_refreshed_type_and_server_backed_publisher_filter():
    vue = (ROOT / "src" / "App.vue").read_text()

    assert "const publicationTypes = computed(() => catalogueState.publicationTypes" in vue
    builder = (ROOT / "src/components/CatalogueFilterBuilder.vue").read_text()
    assert "publisher: 'publishers'" in vue
    assert "await fetchFacetSuggestions(field, value, signal, applied, op, path)" in vue
    assert "publisherSuggestionsUrl" in vue
    assert "publisher: catalogueState.activeFilters?.publisher || ''" in vue
    assert 'v-model="row.values[i]"' in builder
    assert "const rule = { field: row.field, op: row.op, values }" in builder
    assert 'v-for="(option,index) in row.suggestions"' in builder
    assert '@click="acceptSuggestion(row,option)"' in builder
    assert "Apply filters" in builder

    apply_state = vue.split("function applyCatalogueState", 1)[1].split(
        "async function fetchImportHealthSummary", 1
    )[0]
    assert "'publicationTypes'" in apply_state
    assert "'publishers'" in apply_state


def test_publisher_lazy_payload_keeps_manual_exact_filter_and_active_label():
    vue = (ROOT / "src" / "App.vue").read_text()
    smoke = (ROOT / "scripts" / "smoke-vue-page.mjs").read_text()

    builder = (ROOT / "src/components/CatalogueFilterBuilder.vue").read_text()
    assert '"publisher": ["Publisher", "text"]' in (ROOT / "lib/Service/catalogue-filter-fields.json").read_text()
    assert "String(v).trim()" in builder
    assert "else apply(row)" in builder
    assert "summary(row.applied)" in builder
    assert "publisher: 'Publisher'" in vue
    assert "publisher_facet_payload_lazy" in smoke
