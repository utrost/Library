<?php

declare(strict_types=1);

use OCA\Library\Service\ItemService;
use OCP\Files\IRootFolder;
use OCP\Server;

define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';

if (($argv[1] ?? '') !== 'remove' || !ctype_digit($argv[2] ?? '')) {
    throw new InvalidArgumentException('Expected remove and the fixture item ID.');
}
$user = 'library-smoke';
$item = Server::get(ItemService::class)->findItem($user, (int)$argv[2]);
if ($item === null || !str_starts_with($item['cachedPath'], '/LibraryLists/Recovery sample ')) {
    throw new RuntimeException('Expected a generated Recovery sample fixture.');
}
$file = Server::get(IRootFolder::class)->getUserFolder($user)->get(ltrim($item['cachedPath'], '/'));
$file->delete();
