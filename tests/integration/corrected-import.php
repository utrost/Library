<?php
declare(strict_types=1);
// Included by the owned metadata fixture after Nextcloud bootstrap.
function ensure(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$id = (int)$state['itemId'];
$second = $folder->get('Science fiction/Orchard Notes')->newFile('Second.epub', $file->getContent());
$scanner->scan($user, (int)$state['rootId']);
$id2 = (int)$db->executeQuery('SELECT i.id FROM *PREFIX*library_items i JOIN *PREFIX*library_files f ON i.library_file_id=f.id WHERE i.user_id=? AND f.file_id=?', [$user,$second->getId()])->fetchOne();
ensure($id2 > 0 && $id2 !== $id, 'Two owned books indexed');
$left = $items->findItem($user,$id);
$right = $items->findItem($user,$id2);
$import = fn(array $rows) => json_encode(['exportKind'=>'library-corrected-metadata','items'=>$rows], JSON_THROW_ON_ERROR);
$conflict = $items->previewCorrectedMetadataImport($user,$import([['libraryFileId'=>$left['libraryFileId'],'fileId'=>$right['fileId'],'title'=>'Wrong book']]));
ensure($conflict['items'][0]['status']==='identity_conflict' && !$conflict['previewToken'], 'Contradictory owned file identities cannot apply');
$payload = $import([['fileId'=>$left['fileId'],'cachedPath'=>'old/path.epub','printedIssue'=>'Vol 9'],
    ['cachedPath'=>$right['cachedPath'],'title'=>'Reviewed title','printedIssue'=>'Vol 3','starred'=>!$right['starred'],'workflowStatus'=>'reading','subjects'=>['Travel'],'lastOpenedAt'=>1234,'description'=>'Reviewed description','classifications'=>['123']]]);
$plan=$items->previewCorrectedMetadataImport($user,$payload);
ensure($plan['items'][0]['changedFields']===['printedIssue'] && count($plan['items'][1]['changes'])===8,'All reviewed fields visible for stable node and path targets');
ensure(!$items->applyCorrectedMetadataImport($user,$payload)['valid'] && !$items->applyCorrectedMetadataImport($user.'-other',$payload,$plan['previewToken'])['valid'],'Apply requires an owned preview');
$items->updateItem($user,$id,['title'=>'Later title correction']);
$applied=$items->applyCorrectedMetadataImport($user,$payload,$plan['previewToken']);
ensure(array_column($applied['items'],'status')===['stale','applied'] && $applied['appliedItems']===1,'Independent stale and applied results');
ensure($items->findItem($user,$id)['title']==='Later title correction' && $items->findItem($user,$id)['printedIssue']===$left['printedIssue'],'Stale row preserved');
$book=$items->findItem($user,$id2);
ensure($book['printedIssue']==='Vol 3' && $book['title']==='Reviewed title' && $book['starred']!==$right['starred'] && $book['lastOpenedAt']===1234 && $book['subjects']===['Travel'] && $book['classifications']===['123'] && $book['workflowStatus']==='reading' && $book['description']==='Reviewed description','Reviewed patch applied');
$onlyIssue=$import([['fileId'=>$left['fileId'],'printedIssue'=>'Vol 9']]);
$plan=$items->previewCorrectedMetadataImport($user,$onlyIssue);
ensure($items->applyCorrectedMetadataImport($user,$onlyIssue,$plan['previewToken'])['changedFields']===1 && $items->findItem($user,$id)['printedIssue']==='Vol 9','Printed issue alone applies');
$exported=array_column($items->exportCorrectedMetadata($user)['items'], null, 'id')[$id];
ensure($exported['lastOpenedAt']===0, 'Fixture has never been opened');
$exported['title']='Only this title changed';
$roundTrip=$items->previewCorrectedMetadataImport($user,$import([$exported]));
ensure($roundTrip['items'][0]['changedFields']===['title'], 'Never-opened export round trip changes only the reviewed title');
$invalid = $import([['fileId'=>$left['fileId'],'publicationDate'=>'2026-02-31'],['cachedPath'=>'Missing.epub']]);
$invalidPlan=$items->previewCorrectedMetadataImport($user,$invalid);
ensure(array_column($invalidPlan['items'],'status')===['invalid','missing'],'Invalid date and missing target reported');
$manifest = json_encode(['manifestKind'=>'library-corrected-metadata-sidecar-manifest','items'=>[
    ['sourcePath'=>$left['cachedPath'],'metadata'=>['title'=>'Sidecar title']],
]]);
$plan=$items->previewCorrectedMetadataImport($user,$manifest);
ensure($plan['items'][0]['changedFields']===['title'] && $items->findItem($user,$id)['title']==='Later title correction','Manifest preview is read only');
$db->executeStatement('UPDATE *PREFIX*library_files SET cached_path=? WHERE user_id=? AND id=?',[$left['cachedPath'],$user,$right['libraryFileId']]);
try {
    ensure($items->previewCorrectedMetadataImport($user,$manifest)['items'][0]['status']==='identity_conflict','Ambiguous legacy path rejected');
    ensure($items->applyCorrectedMetadataImport($user,$manifest,$plan['previewToken'])['items'][0]['status']==='stale','Path claimed by another book after preview');
} finally {
    $db->executeStatement('UPDATE *PREFIX*library_files SET cached_path=? WHERE user_id=? AND id=?',[$right['cachedPath'],$user,$right['libraryFileId']]);
}
echo "Corrected metadata import integration passed\n";
