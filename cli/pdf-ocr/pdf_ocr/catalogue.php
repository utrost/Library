<?php
// Executed inside the user's configured Nextcloud container. Only JSON arrives on stdin.
use OCA\Library\Service\ItemService;
use OCA\Library\Service\ManagedShelfEvents;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\Server;

require '/var/www/html/lib/base.php';

function fillDescription(array $input): array {
    $uid = $input['user'];
    $folder = Server::get(IRootFolder::class)->getUserFolder($uid);
    $file = $folder->get(ltrim($input['path'], '/'));
    if (!$file instanceof File || !$file->isReadable()) {
        throw new RuntimeException('PDF not readable through Nextcloud');
    }
    $db = Server::get(IDBConnection::class);
    $rows = $db->executeQuery(
        'SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id AND i.user_id=f.user_id WHERE i.user_id=? AND f.file_id=? AND f.cached_path=?',
        [$uid, $file->getId(), $input['path']]
    )->fetchAll();
    if (count($rows) !== 1) {
        throw new RuntimeException('No unique indexed Library item at this path; refresh the shelf and retry');
    }
    $id = (int)$rows[0]['id'];
    $items = Server::get(ItemService::class);
    $item = $items->findItem($uid, $id);
    if ($item === null) {
        throw new RuntimeException('Library item no longer available');
    }
    if (trim((string)$item['description']) !== '') {
        return ['status'=>'already_filled', 'item'=>$id];
    }
    $stream = $file->fopen('rb');
    if (!is_resource($stream)) {
        throw new RuntimeException('Unable to verify PDF identity');
    }
    try {
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        if (!hash_equals($input['sha256'], hash_final($hash))) {
            throw new RuntimeException('PDF contents differ; refresh the Nextcloud file and retry');
        }
    } finally {
        fclose($stream);
    }
    $saved = $items->updateItem($uid, $id, ['description'=>$input['description']], $item['metadataRevision'],
        afterSave: static fn(array $before, array $after) => ManagedShelfEvents::localOnly($db, $uid, $id, $before, $after));
    if (($saved['description'] ?? null) !== $input['description']) {
        throw new RuntimeException('Catalogue save was not verified');
    }
    return ['status'=>'saved', 'item'=>$id];
}

try {
    echo json_encode(fillDescription(json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
