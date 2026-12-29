<?php
declare(strict_types=1);
namespace OCA\Library\Service;

use OCA\Library\Metadata\{DocumentReader,PublicationMetadataService};
use OCP\Files\File;
use OCP\IDBConnection;

/** Compare the external metadata once, then establish each publication's own catalogue intent and embedded values. */
final class CompanionOpfEvidence {
    private const DC='http://purl.org/dc/elements/1.1/';
    private const OPF='http://www.idpf.org/2007/opf';
    private const FIELDS=['title'=>'title','publisher'=>'publisher','language'=>'language','subject'=>'subjects',
        'description'=>'description','creator'=>'authors','date'=>'publicationDate'];

    public function __construct(private IDBConnection $db,private ItemService $items,private PublicationMetadataService $reader) {}

    private function readFields(File $opf): array {
        if ($opf->getSize()>2097152) throw new \LengthException('unsupported_sidecar');
        $xml=$opf->getContent();
        if (strlen($xml)!==$opf->getSize()) throw new \DomainException('source_changed');
        $doc=new \DOMDocument();
        if (!@$doc->loadXML($xml,LIBXML_NONET) || $doc->doctype!==null) throw new \DomainException('unrecognized_opf');
        $root=$doc->documentElement;
        if ($root->localName!=='package' || !in_array($root->namespaceURI,[self::OPF,null],true)) throw new \DomainException('unrecognized_opf');
        $fields=[];$unmapped=[];$metadata=0;
        foreach ($doc->childNodes as $outside) {
            if ($outside!==$root && ($outside instanceof \DOMProcessingInstruction || trim($outside->textContent)!=='')) $unmapped[]=$outside->nodeName;
        }
        foreach ($root->attributes as $attr) if ($attr->name!=='version' || $attr->namespaceURI!==null) $unmapped[]='package/@'.$attr->nodeName;
        foreach ($root->childNodes as $section) {
            if (!$section instanceof \DOMElement) {
                if (trim($section->textContent)!=='') $unmapped[]='package/'.$section->nodeName;
                continue;
            }
            if ($section->localName!=='metadata' || $section->namespaceURI!==$root->namespaceURI) {
                if (!in_array($section->localName,['manifest','spine'],true) || $section->namespaceURI!==$root->namespaceURI
                    || $section->hasAttributes() || $section->childElementCount || trim($section->textContent)!=='') $unmapped[]=$section->nodeName;
                continue;
            }
            ++$metadata;
            if ($section->hasAttributes()) $unmapped[]='metadata/@*';
            foreach ($section->childNodes as $tag) {
                if (!$tag instanceof \DOMElement) {
                    if (trim($tag->textContent)!=='') $unmapped[]='metadata/'.$tag->nodeName;
                    continue;
                }
                $field=self::FIELDS[$tag->localName] ?? null;
                if ($tag->namespaceURI!==self::DC || !$field || $tag->hasAttributes() || $tag->childElementCount) {
                    $unmapped[]=$tag->nodeName;
                    continue;
                }
                $value=trim($tag->textContent);
                if ($value!=='') $fields[$field][]=$value;
            }
        }
        if ($metadata!==1 || !$fields) $unmapped[]='metadata';
        foreach ($fields as $field=>$values) if (!in_array($field,['authors','subjects','language'],true) && count($values)>1) $unmapped[]=$field;
        return [$fields,array_values(array_unique($unmapped))];
    }

    public function review(string $uid,int $root,File $opf,array $candidates): array {
        [$fields,$unmapped]=$this->readFields($opf);
        $parent=$opf->getParent();
        $books=[];
        $covered=[];
        $consistent=true;
        $owners=[];
        foreach ($candidates as $name) {
            $book=$parent->get($name);
            if (!$book instanceof File || !$book->isReadable() || $book->getMountPoint()->getMountType()==='shared') throw new \DomainException('ineligible_source');
            $itemId=$this->db->executeQuery("SELECT i.id FROM *PREFIX*library_files f JOIN *PREFIX*library_items i ON i.library_file_id=f.id AND i.user_id=f.user_id
                WHERE f.user_id=? AND f.root_id=? AND f.file_id=? AND f.scan_status='indexed'",[$uid,$root,$book->getId()])->fetchOne();
            if (!$itemId) throw new \DomainException('discovery_required');
            $item=$this->items->findItem($uid,(int)$itemId) ?? throw new \DomainException('discovery_required');
            $item=ShelfFieldMerge::catalogue($item);
            $pdf=strtolower(pathinfo($name,PATHINFO_EXTENSION))==='pdf';
            $meta=$pdf ? DocumentReader::pdf($book,true) : $this->reader->extract($book);
            if (!$meta || isset($meta['error']) || (!$pdf && $this->reader->getLastError()!==null)) throw new \DomainException('metadata_unreadable');
            $values=[];
            $wholeBook=true;
            foreach ($fields as $field=>$raw) {
                $external=ShelfFieldMerge::values($field,$raw);
                $embedded=ShelfFieldMerge::values($field,$meta[$field] ?? null);
                $catalogue=ShelfFieldMerge::values($field,$item[$field] ?? null);
                $matches=!isset($meta['_ambiguous'][$field]) && $catalogue===$embedded;
                if (!$matches) $consistent=false;
                // Coverage requires the complete field on a single identified book, including contributor order.
                if ($matches && $external===$embedded) $covered[$field]=true;
                else $wholeBook=false;
                $values[$field]=['catalogue'=>$catalogue,'embedded'=>$embedded,'source'=>$item['fieldSources'][$field==='authors' ? 'creators' : $field] ?? null,
                    'state'=>isset($meta['_ambiguous'][$field]) ? 'ambiguous' : ($matches ? 'matching' : 'compare')];
            }
            if ($wholeBook && $fields) $owners[]=(int)$itemId;
            $books[]=['name'=>$name,'itemId'=>(int)$itemId,'fileId'=>$book->getId(),'etag'=>$book->getEtag(),
                'catalogueRevision'=>$item['metadataRevision'],'fields'=>$values];
        }
        $unresolved=array_values(array_diff(array_keys($fields),array_keys($covered)));
        return ['externalFields'=>$fields,'unmapped'=>$unmapped,'unresolved'=>$unresolved,'matchingBookIds'=>$owners,'books'=>$books,
            'status'=>$consistent && !$unresolved && !$unmapped && $owners ? 'verified' : 'review'];
    }
}
