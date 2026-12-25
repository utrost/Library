from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
APP = ROOT / "src" / "App.vue"
ROUTES = ROOT / "appinfo" / "routes.php"
PAGE = ROOT / "lib" / "Controller" / "PageController.php"
TAGS = ROOT / "lib" / "Service" / "FileTagService.php"


def test_routes_expose_bounded_tag_and_classification_suggestion_endpoints():
    routes = ROUTES.read_text()
    page = PAGE.read_text()

    assert "'/catalogue/tag-suggestions'" in routes
    assert "'/catalogue/classification-suggestions'" in routes
    assert "public function tagSuggestions(): JSONResponse" in page
    assert "public function classificationSuggestions(): JSONResponse" in page
    assert "unset($filters['tag'])" in page
    assert "unset($filters['classification'])" in page
    assert "mb_strlen($query) < 2" in page
    assert "mb_strlen($query) < 3" in page


def test_tag_suggestions_are_prefix_bounded_and_do_not_eagerly_serialize_all_tags():
    tags = TAGS.read_text()
    page = PAGE.read_text()
    app = APP.read_text()

    assert "public function visibleAssignableTagSuggestions" in tags
    assert "str_starts_with(mb_strtolower($name), $prefix)" in tags
    assert "array_slice(array_values($tagNames), 0, max(1, $limit))" in tags
    assert "visibleAssignableTagSuggestions($query, 20)" in page
    assert "tagSuggestionsUrl" in app
    builder = (ROOT / "src/components/CatalogueFilterBuilder.vue").read_text()
    rules = (ROOT / "src/catalogue-rules.js").read_text()
    assert "tag: 'tags'" in app
    assert "['year','tag'].includes(field) ? 2 : 3" in app
    assert '@click="acceptSuggestion(row,option)"' in builder
    assert "params.set('rules', JSON.stringify(group))" in rules
    assert "params.delete('tagSearch')" in (ROOT / "src/catalogue-filter-params.js").read_text()


def test_classification_typeahead_replaces_eager_classification_dropdown():
    app = APP.read_text()
    page = PAGE.read_text()

    assert "classificationSuggestionsUrl" in app
    builder = (ROOT / "src/components/CatalogueFilterBuilder.vue").read_text()
    assert "classification: 'classifications'" in app
    assert "await fetchFacetSuggestions(field, value, signal, applied, op, path)" in app
    assert 'role="listbox"' in builder
    assert '@click="acceptSuggestion(row,option)"' in builder
    assert "row.values[row.input]" in builder
    assert "select v-model=\"activeFilters.classification\"" not in app
    assert "params.delete('classificationSearch')" in (ROOT / "src/catalogue-filter-params.js").read_text()
    assert "'classifications' => []" in (ROOT / "lib" / "Service" / "CatalogueQueryService.php").read_text()
    assert "'classificationSuggestionsUrl'" in page
