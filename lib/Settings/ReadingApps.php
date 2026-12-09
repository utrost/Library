<?php
declare(strict_types=1);

namespace OCA\Library\Settings;

use OCA\Library\Reader\ReaderConnections;
use OCA\Library\Reader\KoreaderSync;
use OCP\IRequest;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

final class ReadingApps implements ISettings {
    public function __construct(private string $userId, private ReaderConnections $connections, private IURLGenerator $urls, private KoreaderSync $sync, private IRequest $request, private IAppManager $apps) {}

    public function getForm(): TemplateResponse {
        Util::addScript('library', 'reading-apps');
        Util::addScript('library', 'reading-app-check-v1');
        $after = $this->request->getParam('afterDocument','');
        $bindings = $this->sync->bindings($this->userId,is_string($after) && preg_match('/^[a-f0-9]{32}$/D',$after) ? $after : '');
        $next = count($bindings)>50 ? $this->urls->linkToRoute('settings.PersonalSettings.index',['section'=>'library','afterDocument'=>$bindings[49]['digest']]) : null;
        return new TemplateResponse('library', 'settings-reading-apps', [
            'check' => $this->urls->linkToRoute('library.reader_connection.check'),
            'viewerVersion' => $this->apps->isEnabledForUser('epubviewer') ? $this->apps->getAppVersion('epubviewer') : null,
            'clear' => $this->urls->linkToRoute('library.reader_connection.clear'),
            'restored' => $this->urls->linkToRoute('library.reader_connection.restored'),
            'bindings' => array_slice($bindings,0,50),
            'next' => $next,
            'syncServer' => substr($this->urls->linkToRouteAbsolute('library.koreader.auth'),0,-strlen('/users/auth')),
            'bind' => $this->urls->linkToRoute('library.reader_connection.bind'),
            'forget' => $this->urls->linkToRoute('library.reader_connection.forget'),
            'devices' => $this->connections->devices($this->userId),
            'create' => $this->urls->linkToRoute('library.reader_connection.create'),
            'revoke' => $this->urls->linkToRoute('library.reader_connection.revoke'),
            'catalogue' => $this->urls->linkToRouteAbsolute('library.opds.index'),
        ], '');
    }

    public function getSection(): string { return 'library'; }
    public function getPriority(): int { return 11; }
}
