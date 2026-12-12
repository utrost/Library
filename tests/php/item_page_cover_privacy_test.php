<?php

declare(strict_types=1);

namespace OCP {
    interface IRequest {}
    interface IUserSession {}
    interface IURLGenerator {}
    final class Util { public static function addStyle(string $app, string $style): void {} public static function addScript(string $app, string $script): void {} }
}
namespace OCP\AppFramework {
    class Controller { public function __construct(protected string $appName, protected \OCP\IRequest $request) {} }
}
namespace OCP\AppFramework\Http {
    class RedirectResponse {
        public array $headers = [];
        public function __construct(public string $url) {}
        public function addHeader(string $key, string $value): void { $this->headers[$key] = $value; }
    }
    class JSONResponse {
        public function __construct(public array $data = [], public int $status = 200) {}
    }
    class TemplateResponse {
        public function __construct(
            public string $app,
            public string $template,
            public array $params = [],
            public string $renderAs = 'user',
            public int $status = 200,
            public array $headers = [],
        ) {}
    }
}
namespace OCP\AppFramework\Http\Attribute {
    #[\Attribute] class NoAdminRequired {}
    #[\Attribute] class NoCSRFRequired {}
    #[\Attribute] class PublicPage {}
}
namespace OCA\Library\AppInfo { final class Application { public const APP_ID = 'library'; } }
namespace OCA\Library\Service {
    class ItemService {
        public static bool $owned = true;
        public function findItem(string $userId, int $itemId): ?array {
            if (!self::$owned) { return null; }
            return [
                'id' => $itemId, 'fileId' => 21, 'fileSize' => 1234567, 'cachedPath' => '/fixture.epub',
                'coverOverrideUrl' => 'https://tracker.invalid/pixel', 'extension' => 'epub',
                'scanStatus' => 'indexed', 'metadataRevision' => 'fixture-revision',
            ];
        }
    }
    class MetadataBatchService {
        public function options(string $uid): array {
            if ($uid !== 'fixture-user') throw new \RuntimeException('Expected owner-scoped options');
            return ['providers' => ['openlibrary'], 'unavailable' => ['googlebooks' => 'key_missing'], 'defaultProvider' => 'openlibrary', 'fields' => []];
        }
    }
    class FileTagService { public function tagsForItems(array $items): array { return []; } public function visibleAssignableTagNames(): array { return []; } }
    class FileCommentService { public function commentsForItems(array $items): array { return []; } }
}
namespace OCA\Library\Reader {
    class DefaultNextcloudFileProvider {
        public function getShowInFilesUrl(int $fileId, string $path): string { return '/files'; }
        public function getDownloadUrl(string $userId, string $path): string { return '/download'; }
    }
}
namespace {
    require_once __DIR__ . '/../../lib/Service/CurationInboxService.php';
    require_once __DIR__ . '/../../lib/Presentation/BookDetailsUrl.php';
    require_once __DIR__ . '/../../lib/Presentation/MetadataStatus.php';
    require_once __DIR__ . '/../../lib/Controller/ItemPageController.php';

    $request = new class implements \OCP\IRequest {
        public string $requestUri = '/apps/library/items/7/sidebar';
        public array $params = [];
        public function getParam(string $key, mixed $default = null): mixed { return $this->params[$key] ?? $default; }
        public function getRequestUri(): string { return $this->requestUri; }
    };
    $session = new class implements \OCP\IUserSession {
        public bool $authenticated = true;
        public function getUser(): ?object { return $this->authenticated ? new class { public function getUID(): string { return 'fixture-user'; } } : null; }
    };
    $urls = new class implements \OCP\IURLGenerator {
        public function linkToRoute(string $route, array $params = []): string {
            if ($route === 'library.cover.show') {
                return '/apps/library/covers/' . ($params['itemId'] ?? '') . (isset($params['refresh']) ? '?refresh=' . $params['refresh'] : '');
            }
            return '/' . str_replace('.', '/', $route);
        }
    };
    $controller = new \OCA\Library\Controller\ItemPageController(
        'library', $request, new \OCA\Library\Service\ItemService(),
        new \OCA\Library\Service\FileTagService(), new \OCA\Library\Service\FileCommentService(),
        new \OCA\Library\Reader\DefaultNextcloudFileProvider(), $session, $urls, null, null, new \OCA\Library\Service\MetadataBatchService(),
    );
    $response = $controller->show(7);
    if ($response->url !== '/library/page/index?details=7' || $response->headers['Cache-Control'] !== 'private, no-store') {
        throw new \RuntimeException('owned legacy bookmark must redirect without rendering an editor');
    }
    $request->params = ['coverRefresh' => '1', 'metadataSaved' => '1', 'metadataError' => '<script>test</script>', 'tagResult' => 'added', 'tagName' => 'a&b', 'returnTo' => '/library/page/index?authors=1&authorId=9', 'untrusted' => 'ignored'];
    parse_str(parse_url($controller->show(7)->url, PHP_URL_QUERY), $query);
    if ($query !== ['details' => '7', ...array_diff_key($request->params, ['untrusted' => true])]) {
        throw new \RuntimeException('supported feedback and return context must survive URL encoding');
    }
    foreach (['https://evil.invalid/', '//evil.invalid/', '/elsewhere', '/library/page/index?details=8', '/library/page/index?returnTo=x', '/library/page/index?item=8', '/library/page/index\\evil', "/library/page/index\n", ['array']] as $invalidReturn) {
        $request->params = ['returnTo' => $invalidReturn];
        if (str_contains($controller->show(7)->url, 'returnTo')) throw new \RuntimeException('unsafe return destination accepted');
    }
    $request->params = [];

    foreach ([[false, true], [true, false]] as [$authenticated, $owned]) {
        $session->authenticated = $authenticated;
        \OCA\Library\Service\ItemService::$owned = $owned;
        $notFound = $controller->show(7);
        if ($notFound->app !== 'core' || $notFound->template !== '404' || $notFound->renderAs !== 'guest' || $notFound->status !== 404 || $notFound->params !== []) {
            throw new \RuntimeException('unauthenticated and non-owned detail reads must return the same generic 404 response');
        }
    }
    foreach ([[false, true], [true, false]] as [$authenticated, $owned]) {
        $session->authenticated = $authenticated;
        \OCA\Library\Service\ItemService::$owned = $owned;
        $notFound = $controller->sidebar('7');
        if ($notFound->status !== 404 || $notFound->data !== ['message' => 'Publication not found.']) {
            throw new \RuntimeException('sidebar reads must not distinguish unauthenticated from another user item');
        }
    }
    $session->authenticated = true;
    \OCA\Library\Service\ItemService::$owned = true;
    $context = $controller->detailsContext('7')->data;
    if ($context['lookupOptions'] !== ['providers' => ['openlibrary'], 'unavailable' => ['googlebooks' => 'key_missing'], 'defaultProvider' => 'openlibrary']) {
        throw new \RuntimeException('Details must expose only provider choices and availability');
    }
    $status = $context['metadataStatus'];
    if (!isset($status['completeness'], $status['confidence'], $status['attention'], $status['personal'])) throw new \RuntimeException('details context missing saved metadata status');
    $sidebar = $controller->sidebar('7');
    if ($sidebar->status !== 200 || ($sidebar->data['item']['id'] ?? null) !== 7 || isset($sidebar->data['item']['coverOverrideUrl'])) {
        throw new \RuntimeException('owned sidebar projection must remain narrow and privacy safe');
    }
    if (($sidebar->data['item']['fileSize'] ?? null) !== 1234567) {
        throw new \RuntimeException('owned sidebar must expose the indexed file size');
    }
    foreach (['0', '-1', '+7', '007', '2147483648', '999999999999999999999999999999', '7[]', '7x'] as $invalidId) {
        $request->requestUri = '/apps/library/items/' . $invalidId . '/sidebar';
        $notFound = $controller->sidebar($invalidId);
        if ($notFound->status !== 404 || $notFound->data !== ['message' => 'Publication not found.']) {
            throw new \RuntimeException('invalid sidebar IDs must use the generic JSON 404');
        }
    }
    $request->requestUri = '/apps/library/items/%37/sidebar';
    $notFound = $controller->sidebar('7');
    if ($notFound->status !== 404 || $notFound->data !== ['message' => 'Publication not found.']) {
        throw new \RuntimeException('encoded sidebar IDs must use the generic JSON 404');
    }
    echo "item page cover privacy runtime tests passed\n";
}
