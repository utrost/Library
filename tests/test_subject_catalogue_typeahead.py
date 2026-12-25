from release_metadata import CURRENT_ASSET_BASENAME, ASSET_REVISION
from pathlib import Path
import re


ROOT = Path(__file__).resolve().parents[1]


def test_subject_suggestions_route_controller_and_lazy_state_contract():
    routes = (ROOT / "appinfo" / "routes.php").read_text()
    page = (ROOT / "lib" / "Controller" / "PageController.php").read_text()
    state = page.split("private function buildCatalogueState", 1)[1]

    assert "page#subjectSuggestions" in routes
    assert "/catalogue/subject-suggestions" in routes
    method = page.split("public function subjectSuggestions()", 1)[1].split("public function yearSuggestions()", 1)[0]
    assert "getParam('subjectSearch', '')" in method
    assert "unset($filters['subject'])" in method
    assert "mb_strlen($query) < 3" in method
    assert "'subjects' =>" in method
    assert "subjectSuggestions($userId, $filters, $query, 20)" in method
    assert "'subjects' => []" in state
    assert "'subjectSuggestionsUrl'" in state


def test_subject_suggestions_use_normalized_index_and_do_not_eager_load_all_subjects():
    service = (ROOT / "lib" / "Service" / "CatalogueQueryService.php").read_text()
    facets = service.split("private function catalogueFacets", 1)[1].split("private function facetFiltersFor", 1)[0]
    method = service.split("public function subjectSuggestions", 1)[1].split("public function yearSuggestions", 1)[0]
    helper = service.split("private function indexedSuggestionValues", 1)[1].split("private function indexedFacetValues", 1)[0]

    assert "'subjects' => []" in facets
    assert "indexedFacetValues($userId, 'subject')" not in facets
    assert "unset($filters['subject'])" in method
    assert "subjectDirectory($userId, $filters, $query, 0)" in method
    assert "valueMappings?->suggestions" not in method
    assert "subjects_json" not in method
    assert "setMaxResults($limit)" in helper
    assert "min($limit, 20)" in method
    assert "mb_strlen($query) < 3" in method
    assert "createNamedParameter($this->escapeLikeParameter($query) . '%')" in helper
    assert not re.search(r"createNamedParameter\([^\n]*['\"]%['\"]\s*\.", helper)

    subject_filter = service.split("foreach (SubjectTopics::filters($filters)", 1)[1].split("$classification =", 1)[0]
    assert "subjectMembership($qb, $userId, $values)" in subject_filter
    assert "subjects_json" not in subject_filter


def test_vue_subject_filter_is_an_exact_match_typeahead_not_a_select():
    app = (ROOT / "src" / "App.vue").read_text()

    builder = (ROOT / "src/components/CatalogueFilterBuilder.vue").read_text()
    rules = (ROOT / "src/catalogue-rules.js").read_text()
    assert "subject: 'subjects'" in app
    assert ':suggest="suggestRule"' in app
    assert 'select v-model="activeFilters.subject" name="subject"' not in app
    assert "Includes topic and narrower subjects" in rules
    assert '@input="suggest(row,row.values[i],i)"' in builder
    assert "Apply filters" in builder
    assert "subjectSuggestionsUrl" in app
    assert "if (facet === 'subject' && builder !== 'topic') params.delete('includeBranches')" in app


def test_current_typeahead_bundle_uses_the_cache_busted_asset_basename():
    build = (ROOT / "scripts" / "build-vue.mjs").read_text()
    controller = (ROOT / "lib" / "Controller" / "PageController.php").read_text()
    template = (ROOT / "templates" / "main.php").read_text()

    assert f"-{ASSET_REVISION}`" in build
    assert f"library-main-{CURRENT_ASSET_BASENAME}" in (ROOT / "lib/Service/FrontendAssets.php").read_text()
    assert f"library-vue-{CURRENT_ASSET_BASENAME}" in (ROOT / "lib/Service/FrontendAssets.php").read_text()
    assert 'data-library-main-script="<?php p(FrontendAssets::VUE_SCRIPT_ASSET); ?>"' in template
