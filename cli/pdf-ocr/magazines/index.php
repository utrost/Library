<?php declare(strict_types=1);
define('OC_CONSOLE', true);
require '/var/www/html/lib/base.php';
use OCP\Server;
use OCA\Library\Service\{WriteBackService,ScanChangeJournal};
$job=json_decode(fgets(STDIN),true,64,JSON_THROW_ON_ERROR);
$uid=$job['user'];$rel=$job['rel'];
$mount=trim($job['mount'],'/');
if (!is_string($rel) || str_contains($rel,"\0") || preg_match('~(?:^|/)(?:\.{0,2})(?:/|$)~',$rel) || !str_ends_with(strtolower($rel),'.pdf'))throw new RuntimeException('Invalid magazine path');
Server::get(\OCP\IUserSession::class)->setUser(Server::get(\OCP\IUserManager::class)->get($uid));
$home=Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($uid);
$node=$home->get($mount.'/'.$rel);$node=Server::get(WriteBackService::class)->writableFile($uid,$node->getId());
$expected=rtrim($job['root'],'/').'/'.$rel;
if ($node->getPath()!==$home->getPath().'/'.$mount.'/'.$rel || realpath($node->getStorage()->getLocalFile($node->getInternalPath()))!==$expected)throw new RuntimeException('Magazine storage identity changed');
$mode=\OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE;$node->lock($mode);
try{
 echo "locked\n";flush();
 $answer=fgets(STDIN);
 if ($answer===false || trim($answer)!=='index')return;
 clearstatcache(true,$expected);$node->getStorage()->getUpdater()->update($node->getInternalPath());
 Server::get(ScanChangeJournal::class)->recordNodePath($node->getPath(),false,$node->getMimeType());
 $index=Server::get(\OCP\IDBConnection::class)->executeQuery('SELECT size,storage_mtime FROM *PREFIX*filecache WHERE fileid=?',[$node->getId()])->fetchAssociative();
 if (!$index || (int)$index['size']!==filesize($expected) || (int)$index['storage_mtime']!==filemtime($expected))throw new RuntimeException('Nextcloud index read-back differs');
 echo "indexed\n";flush();
}finally{$node->unlock($mode);}
