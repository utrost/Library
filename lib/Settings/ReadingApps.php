<?php
declare(strict_types=1);

namespace OCA\Library\Settings;

use OCA\Library\Reader\ReaderConnections;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

final class ReadingApps implements ISettings {
    public function __construct(private string $userId, private ReaderConnections $connections, private IURLGenerator $urls) {}

    public function getForm(): TemplateResponse {
        Util::addScript('library', 'reading-apps');
        return new TemplateResponse('library', 'settings-reading-apps', [
            'devices' => $this->connections->devices($this->userId),
            'create' => $this->urls->linkToRoute('library.reader_connection.create'),
            'revoke' => $this->urls->linkToRoute('library.reader_connection.revoke'),
            'catalogue' => $this->urls->linkToRouteAbsolute('library.opds.index'),
        ], '');
    }

    public function getSection(): string { return 'library'; }
    public function getPriority(): int { return 11; }
}
