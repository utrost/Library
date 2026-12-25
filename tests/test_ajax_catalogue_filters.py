from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_catalogue_search_contract_includes_description_and_cached_path():
    service = (ROOT / "lib" / "Service" / "ItemDerivedIndex.php").read_text()

    assert "searchDocumentForRow" in service
    assert "(string)($row['description'] ?? '')" in service
    assert "(string)($row['cached_path'] ?? '')" in service


def test_page_controller_exposes_json_catalogue_endpoint_reusing_catalogue_state():
    routes = (ROOT / "appinfo" / "routes.php").read_text()
    controller = (ROOT / "lib" / "Controller" / "PageController.php").read_text()

    assert "['name' => 'page#catalogue', 'url' => '/catalogue', 'verb' => 'GET']" in routes
    assert "use OCP\\AppFramework\\Http\\JSONResponse;" in controller
    assert "public function catalogue(): JSONResponse" in controller
    assert "private function buildCatalogueState(string $userId, array $filterOverrides = [], array $pageContext = [], string $surface = 'catalogue_api'): array" in controller
    assert "$state = $this->buildCatalogueState($userId, [], [], 'catalogue_api');" in controller


def test_page_controller_preserves_accepted_catalogue_view_in_initial_state_and_pagination(catalogue_navigation):
    display = catalogue_navigation["display"]

    assert "'view' => trim((string)$request->getParam('view', 'compact'))" in (ROOT / "lib/Http/CatalogueFilterRequest.php").read_text()
    for view in ("compact", "gallery", "list", "shelf"):
        assert display[view]["view"] == view
    assert display["invalid"]["view"] == "compact"
    assert catalogue_navigation["next"]["view"] == "list"


def test_vue_filters_fetch_catalogue_json_without_full_page_reload(catalogue_ui):
    app = (ROOT / "src" / "App.vue").read_text()

    assert "const catalogueState = reactive" in app
    assert "catalogueEndpointUrl" in app
    assert "async function submitFiltersAjax" in app
    assert "history.replaceState" in app
    assert "fetch(catalogueEndpointUrl.value" in app
    assert "@submit.prevent=\"submitFiltersAjax\"" in app
    assert "@input=\"scheduleFilterSubmit\"" not in app
    assert 'data-library-quick-search type="search" name="q"' in app
    builder = (ROOT / "src/components/CatalogueFilterBuilder.vue").read_text()
    assert "format: formats.value" in app
    assert '@change="!multiple.includes(row.op) && apply(row)"' in builder
    assert '@apply="applyRuleGroup"' in app
    assert "await submitFiltersAjax(null, { params: ruleParams(" in app
    assert 'select' in catalogue_ui['desktop'] and 'name="workflowStatus"' in catalogue_ui['desktop']


def test_browser_smoke_proves_ajax_filter_without_navigation():
    smoke = (ROOT / "scripts" / "smoke-browser-page.mjs").read_text()

    assert "browser_ajax_filter_fetch_calls" in smoke
    assert "browser_ajax_filter_no_navigation" in smoke
    assert "browser_ajax_filter_endpoint" in smoke


def test_browser_smoke_proves_keyboard_search_shortcuts():
    smoke = (ROOT / "scripts" / "smoke-browser-page.mjs").read_text()

    assert "browser_keyboard_search_focus" in smoke
    assert "browser_keyboard_search_escape_clears" in smoke
    assert "browser_keyboard_search_escape_fetches" in smoke
