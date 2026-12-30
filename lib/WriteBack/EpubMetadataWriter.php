<?php
declare(strict_types=1);
namespace OCA\Library\WriteBack;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/** Changes selected package metadata only. Never extracts archive paths to the filesystem. */
final class EpubMetadataWriter {
    public const MAX_BYTES=134217728;
    public const OPF='http://www.idpf.org/2007/opf';
    private const DC='http://purl.org/dc/elements/1.1/';
    public const FIELDS=['title','authors','publisher','language','publicationDate','description','subjects','identifiers'];
    public const PERIODICAL = ['publication'=>'prism:publicationName','printedIssue'=>'prism:number','coverDateLabel'=>'library:coverDateLabel','coverDateEnd'=>'library:coverDateEnd','seriesNumber'=>'library:collectionPosition'];
    public const DC_NAMES = ['authors'=>'creator','publicationDate'=>'date','subjects'=>'subject','identifiers'=>'identifier'];
    public static function syncFields(): array { return [...self::FIELDS,'series',...array_keys(self::PERIODICAL)]; }

    public const CLASSIFICATION_KEYS = ['DDC'=>'dewey_decimal_class','LCC'=>'lc_classifications'];

    public static function editedSyncFields(): array { return [...self::syncFields(), ...array_keys(self::CLASSIFICATION_KEYS)]; }

    public static function historicalFields(): array { return [...self::editedSyncFields(),'genre','subtitle']; }

    public static function classificationValues(array $labels): array {
        $values = array_fill_keys(array_keys(self::CLASSIFICATION_KEYS), []);
        foreach ($labels as $label) {
            if (is_string($label) && preg_match('/^(DDC|LCC):\s*(\S.*)$/uD', $label, $m)) $values[$m[1]][] = trim($m[2]);
        }
        foreach (array_keys($values) as $scheme) sort($values[$scheme], SORT_STRING);
        return $values;
    }

    private function xml(string $content): DOMDocument {
        if (strlen($content)>2097152 || stripos($content,'<!DOCTYPE')!==false || stripos($content,'<!ENTITY')!==false) throw new \DomainException('unsupported_epub');
        $doc=new DOMDocument();$old=libxml_use_internal_errors(true);
        try { if (!$doc->loadXML($content,LIBXML_NONET|LIBXML_COMPACT)) throw new \DomainException('unsupported_epub'); }
        finally { libxml_clear_errors();libxml_use_internal_errors($old); }
        return $doc;
    }
    private function package(ZipArchive $zip): array {
        if ($zip->numFiles<3 || $zip->numFiles>10000 || $zip->getFromName('mimetype',32)!=='application/epub+zip') throw new \DomainException('unsupported_epub');
        $seen=[];$entries=[];
        for ($i=0;$i<$zip->numFiles;$i++) {
            $s=$zip->statIndex($i);$name=$s['name'];
            if (isset($seen[$name]) || str_starts_with($name,'/') || str_contains($name,'\\') || preg_match('~(?:^|/)\.\.(?:/|$)|[\x00-\x1f]~',$name) || ($s['encryption_method'] ?? 0)!==0) throw new \DomainException('unsupported_epub');
            $seen[$name]=true;$entries[$name]=['crc'=>$s['crc'],'size'=>$s['size']];
        }
        foreach (['META-INF/encryption.xml','META-INF/signatures.xml','META-INF/rights.xml'] as $name) if (isset($seen[$name])) throw new \DomainException('protected_epub');
        $container=$zip->getFromName('META-INF/container.xml',2097153);
        if (!is_string($container)) throw new \DomainException('unsupported_epub');
        $doc=$this->xml($container);$rootfiles=$doc->getElementsByTagNameNS('urn:oasis:names:tc:opendocument:xmlns:container','rootfile');
        if ($rootfiles->length!==1) throw new \DomainException('multiple_renditions');
        $path=$rootfiles->item(0)->getAttribute('full-path');
        if (!isset($seen[$path]) || $entries[$path]['size']>2097152) throw new \DomainException('unsupported_epub');
        $content=$zip->getFromName($path,2097153);
        if (!is_string($content)) throw new \DomainException('unsupported_epub');
        $package=$this->xml($content);$root=$package->documentElement;
        if ($root->namespaceURI!==self::OPF || $root->localName!=='package' || !in_array($root->getAttribute('version'),['1.0','2.0','3.0'],true)) throw new \DomainException('unsupported_epub');
        $xpath=new DOMXPath($package);$xpath->registerNamespace('opf',self::OPF);$xpath->registerNamespace('dc',self::DC);
        $metadata=$xpath->query('/opf:package/opf:metadata');
        if ($metadata->length!==1) throw new \DomainException('unsupported_epub');
        return [$path,$package,$xpath,$metadata->item(0),$entries];
    }
    public function proposed(array $item): array {
        $periodical = [];
        foreach (self::PERIODICAL as $field=>$name) {
            $value = (string)($item[$field] ?? '');
            $periodical[$field] = $value === '' ? [] : [$value];
        }
        $extension = strtolower($item['extension'] ?? '');
        if (in_array($extension, ['cbz', 'cbr'], true) || ($extension === 'rar' && ($item['publicationType'] ?? '') === 'comic')) {
            // ComicInfo Number follows the curated series part or the printed issue.
            // Both the preview and the locked write use this projection.
            foreach ([$item['canonicalSeries'][0]['part'] ?? '', $item['printedIssue'] ?? ''] as $candidate) {
                if (trim((string)$candidate) === '') continue;
                $periodical['seriesNumber'] = [(string)$candidate];
                break;
            }
        }
        $series = trim((string)($item['canonicalSeries'][0]['name'] ?? $item['series'] ?? ''));
        $periodical['series'] = $series === '' ? [] : [$series];
        if (!empty($item['_historicalFields'])) {
            $periodical['genres']=\OCA\Library\Service\ShelfFieldMerge::values('genres',$item['genre'] ?? '');
            $periodical['subtitle']=\OCA\Library\Service\ShelfFieldMerge::values('subtitle',$item['subtitle'] ?? '');
        }
        if (!empty($item['_managedShelf'])) {
            foreach (['series','subtitle','genres'] as $field) $periodical[$field]=\OCA\Library\Service\ShelfFieldMerge::values($field,$item[$field] ?? null);
        }
        return $periodical + self::classificationValues($item['classifications'] ?? []) + ['classifications'=>$item['classifications'] ?? [],'title'=>[(string)$item['title']],
            // A reviewed empty assignment means remove creators; do not resurrect imported names.
            'authors'=>in_array($item['authorSyncStatus'] ?? null,[0,2],true) ? array_column($item['canonicalAuthors'] ?? [],'name') : ($item['authors'] ?? []),
            'publisher'=>array_values(array_filter([(string)($item['publisher'] ?? '')])),
            'language'=>array_values(array_filter(array_map('trim',preg_split('/[;\r\n]+/',(string)($item['language'] ?? ''))))),
            'publicationDate'=>array_values(array_filter([(string)($item['publicationDate'] ?? '')])),
            'description'=>array_values(array_filter([(string)($item['description'] ?? '')])),
            'subjects'=>$item['subjects'] ?? [],
            'identifiers'=>array_values(array_filter(array_map(static fn($i)=>(($i['valid'] ?? false) && in_array($i['scheme'] ?? '',['isbn','issn','asin','ggkey'],true)) ? strtoupper($i['scheme']).':'.($i['scheme']==='ggkey' ? preg_replace('/^GGKEY\\s*:\\s*/i','',$i['displayValue']) : $i['normalizedValue']) : null,$item['identifiers'] ?? [])))];
    }
    private function edit(DOMDocument $doc, DOMXPath $xp, DOMElement $metadata,array $item,array $fields,?array $portable): array {
        $proposed=$portable['values'] ?? $this->proposed($item);$before=[];$after=[];
            $names=self::DC_NAMES;
            foreach ($fields as $field) {
                if ((!empty($item['_historicalFields']) && in_array($field,['subtitle','genres'],true)) || $field === 'series' || (!empty($item['_managedShelf']) && in_array($field,['seriesNumber','subtitle','genres'],true))) {
                    [$before[$field],$after[$field]]=ShelfBookFields::edit($doc,$xp,$metadata,$field,$proposed[$field]);
                    continue;
                }
                if ($field === 'classifications' || isset(self::CLASSIFICATION_KEYS[$field])) {
                    [$before[$field],$after[$field]] = $this->classifications($doc,$xp,$metadata,$proposed[$field],$field);
                    continue;
                }
                if (isset(self::PERIODICAL[$field])) {
                    $name = self::PERIODICAL[$field];
                    $nodes = $xp->query('/opf:package/opf:metadata/opf:meta[@property="'.$name.'" or @name="'.$name.'"]');
                    if ($nodes->length > 1) throw new ComplexMetadataException($field);
                    $node = $nodes->item(0);
                    $before[$field] = $node ? [$node->hasAttribute('name') ? $node->getAttribute('content') : $node->textContent] : [];
                    $after[$field] = $proposed[$field];
                    if (in_array($field,['publication','seriesNumber'],true) && $xp->query('/opf:package/opf:metadata/opf:meta[starts-with(@name,"calibre:series") or starts-with(@property,"calibre:series") or @property="belongs-to-collection"]')->length) {
                        $imported=(new \OCA\Library\Metadata\OpfEpubMetadataExtractor())->parseOpfMetadata($doc->saveXML(),'opf');
                        if (!$node && isset($imported[$field])) $before[$field]=[(string)$imported[$field]];
                        // Clearing an override could resurrect the unrelated collection on import.
                        if (!$after[$field] && $before[$field]) throw new ComplexMetadataException($field);
                    }
                    if ($after[$field] === $before[$field]) continue;
                    if ($node && ($node->hasAttribute('id') || $node->hasAttribute('refines') || $node->childElementCount)) throw new ComplexMetadataException($field);
                    if (!$after[$field]) { if ($node) $metadata->removeChild($node); continue; }
                    if (!$node) {
                        $node=$doc->createElementNS(self::OPF,'meta');
                        $key=$doc->documentElement->getAttribute('version')==='3.0' ? 'property' : 'name';
                        $node->setAttribute($key,$name);
                        if ($key==='property') {
                            $prefix=explode(':',$name)[0];
                            $uri=$prefix==='prism' ? 'http://prismstandard.org/namespaces/basic/2.0/' : 'https://github.com/utrost/Library/ns/metadata/1/';
                            $decl=$doc->documentElement->getAttribute('prefix');
                            if (preg_match('/(?:^|\\s)'.preg_quote($prefix,'/').':\\s+(\\S+)/',$decl,$m)) {
                                if ($m[1]!==$uri) throw new ComplexMetadataException($field);
                            } else $doc->documentElement->setAttribute('prefix',trim($decl.' '.$prefix.': '.$uri));
                        }
                        $metadata->appendChild($node);
                    }
                    if ($node->hasAttribute('name')) $node->setAttribute('content',$after[$field][0]);
                    else $node->textContent=$after[$field][0];
                    continue;
                }
                $local=$names[$field] ?? $field;
                $nodes=iterator_to_array($xp->query('/opf:package/opf:metadata/dc:'.$local));
                $before[$field]=array_map(static fn($n)=>$n->textContent,$nodes);
                $values=$proposed[$field];
                if ($field === 'subjects' && isset($item['subjectDelta'])) {
                    $delta = $item['subjectDelta'];
                    $removed = array_map('mb_strtolower',$delta['remove']);
                    $values = array_values(array_filter($before[$field],static fn($s)=>!in_array(mb_strtolower($s),$removed,true)));
                    $add = empty($delta['requireRemoved']) || count($values)<count($before[$field]) ? $delta['add'] : [];
                    foreach ($add as $s) if (!in_array(mb_strtolower($s),array_map('mb_strtolower',$values),true)) $values[]=$s;
                }
                if ($field === 'subjects' && isset($item['subjectPolicy'])) {
                    $delta = $item['subjectDelta'] ?? [];
                    $matches = array_intersect(array_map('mb_strtolower',$before[$field]),array_map('mb_strtolower',$delta['remove'] ?? []));
                    if (empty($delta['requireRemoved']) || $matches) {
                        [$values,$previous,$inherited] = InheritedSubjects::edit($xp,$metadata,$before[$field],$proposed[$field],$item['subjectPolicy'],$values,!empty($item['_catalogueWins']));
                        if ($previous || $inherited) {
                            $before['inheritedSubjects'] = $previous;
                            $after['inheritedSubjects'] = $inherited;
                        }
                    }
                }
                if (in_array($field,['title','language'],true) && (!$values || trim($values[0])==='')) throw new \InvalidArgumentException('required_metadata');
                if ($field==='title' && count($nodes)>1) throw new ComplexMetadataException($field);
                if ($field==='identifiers') {
                    // Keep the publication's unique identifier and unknown schemes intact.
                    $retained=$before[$field];
                    if (!empty($item['_catalogueWins'])) {
                        $retained=[];
                        foreach ($nodes as $node) {
                            $old=$node->textContent;
                            if (!preg_match('/^(ISBN|ISSN|ASIN|GGKEY):/i',$old) || in_array($old,$values,true)) {
                                $retained[]=$old;
                                continue;
                            }
                            // The publication identity and refined identifiers cannot be cleared safely.
                            if ($node->hasAttributes() || $node->childElementCount) throw new ComplexMetadataException($field);
                            $metadata->removeChild($node);
                        }
                    }
                    foreach ($values as $value) if (!in_array($value,$before[$field],true)) { $node=$doc->createElementNS(self::DC,'dc:identifier');$node->appendChild($doc->createTextNode($value));$metadata->appendChild($node); }
                    $after[$field]=array_values(array_unique(array_merge($retained,$values)));continue;
                }
                $singleManagedAuthor = $field === 'authors' && !empty($item['_managedShelf'])
                    && $doc->documentElement->getAttribute('version') === '2.0' && count($nodes) === 1 && count($values) === 1
                    && !$nodes[0]->childElementCount && in_array($nodes[0]->getAttributeNS(self::OPF,'role'),['','aut'],true);
                foreach ($nodes as $node) {
                    if ($portable !== null && $node->hasAttributeNS('http://www.w3.org/XML/1998/namespace','lang') && count($nodes)>1) throw new ComplexMetadataException($field);
                    $id=$node->getAttribute('id');
                    if ($id!=='') foreach ($xp->query('/opf:package/opf:metadata/opf:meta[@refines]') as $refinement) if ($refinement->getAttribute('refines')==='#'.$id) throw new ComplexMetadataException($field);
                    // Preserve uncommon attributes rather than guessing their semantics.
                    foreach ($node->attributes as $attribute) {
                        if ($singleManagedAuthor && $attribute->namespaceURI === self::OPF && in_array($attribute->localName,['role','file-as'],true)) continue;
                        if (!in_array($attribute->localName,['id','lang'],true)) throw new ComplexMetadataException($field);
                    }
                    // A sort name belongs to the old credit. Let readers sort the new name until an explicit sort is supplied.
                    if ($singleManagedAuthor && $before[$field] !== $values) $node->removeAttributeNS(self::OPF,'file-as');
                }
                foreach ($values as $i=>$value) {
                    if (!is_string($value) || strlen($value)>262144) throw new \InvalidArgumentException('metadata_limit');
                    $node=$nodes[$i] ?? $doc->createElementNS(self::DC,'dc:'.$local);
                    while ($node->firstChild) $node->removeChild($node->firstChild);
                    $node->appendChild($doc->createTextNode($value));
                    if (!$node->parentNode) $metadata->appendChild($node);
                }
                foreach (array_slice($nodes,count($values)) as $node) {
                    if ($node->hasAttribute('id')) throw new ComplexMetadataException($field);
                    $metadata->removeChild($node);
                }
                $after[$field]=$values;
            }
        return [$before,$after];
    }

    /** Update only the two representable schemes. Preserve other bibliography keys and contributor data. */
    private function classifications(DOMDocument $doc, DOMXPath $xp, DOMElement $metadata, array $values, string $field): array {
        $nodes=$xp->query('/opf:package/opf:metadata/opf:meta[@name="ebooksorter:bibliography" or @property="ebooksorter:bibliography"]');
        if ($nodes->length>1) throw new ComplexMetadataException('classifications');
        $node=$nodes->item(0);
        $raw=$node===null ? '{}' : ($node->hasAttribute('name') ? $node->getAttribute('content') : $node->textContent);
        $data=json_decode($raw);
        if (!is_object($data)) throw new ComplexMetadataException('classifications');
        $scoped=isset(self::CLASSIFICATION_KEYS[$field]);
        $keys=$scoped ? [$field=>self::CLASSIFICATION_KEYS[$field]] : self::CLASSIFICATION_KEYS;
        $grouped=['DDC'=>[],'LCC'=>[]];
        if ($scoped) {
            $grouped[$field]=$values;
        } else {
            foreach ($values as $value) {
                if (!preg_match('/^(DDC|LCC):\s*(.+)$/uD',$value,$m)) throw new ComplexMetadataException('classifications');
                $grouped[$m[1]][]=$m[2];
            }
        }
        $before=[];
        foreach ($keys as $scheme=>$key) {
            $old=property_exists($data,$key) ? $data->$key : [];
            if (!is_array($old) || count(array_filter($old,'is_string'))!==count($old)) throw new ComplexMetadataException('classifications');
            foreach ($old as $code) $before[]=$scoped ? $code : $scheme.': '.$code;
            if ($old!==$grouped[$scheme]) $data->$key=$grouped[$scheme];
        }
        sort($before,SORT_STRING); sort($values,SORT_STRING);
        if ($before!==$values) {
            if (!$node) {
                $node=$doc->createElementNS(self::OPF,'meta');
                $node->setAttribute('name','ebooksorter:bibliography'); $metadata->appendChild($node);
            }
            $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            if ($node->hasAttribute('name')) $node->setAttribute('content',$json);
            else $node->textContent=$json;
        }
        return [$before,$values];
    }

    public function prepareSidecar(string $path,array $item,array $fields,bool $inspect=false): array {
        if (filesize($path)>2097152 || array_diff($fields,[...self::editedSyncFields(),'classifications',...(!empty($item['_managedShelf']) ? ['series','subtitle','genres'] : [])])) throw new \DomainException('unsupported_opf');
        $doc=$this->xml(file_get_contents($path));
        if ($doc->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#','Signature')->length ||
            $doc->getElementsByTagNameNS('http://www.w3.org/2001/04/xmlenc#','EncryptedData')->length) throw new \DomainException('protected_opf');
        $xp=new DOMXPath($doc); $xp->registerNamespace('opf',self::OPF); $xp->registerNamespace('dc',self::DC);
        $nodes=$xp->query('/opf:package/opf:metadata');
        if ($nodes->length!==1) throw new \DomainException('unsupported_opf');
        [$before,$after]=$this->edit($doc,$xp,$nodes->item(0),$item,$fields,null);
        if (!$inspect && $before!==$after) {
            $bytes=$doc->saveXML();
            if (!is_string($bytes) || strlen($bytes)>2097152 || file_put_contents($path,$bytes)!==strlen($bytes)) throw new \RuntimeException('staging_failed');
            $again=$this->xml(file_get_contents($path));
            $verify=new DOMXPath($again); $verify->registerNamespace('opf',self::OPF); $verify->registerNamespace('dc',self::DC);
            [$actual]=$this->edit($again,$verify,$verify->query('/opf:package/opf:metadata')->item(0),$item,$fields,null);
            // A removed marker is omitted by the reader.
            if (isset($after['inheritedSubjects'])) $actual['inheritedSubjects'] ??= [];
            foreach ($after as $field=>$values) {
                if (($actual[$field] ?? null) !== $values) throw new \DomainException('metadata_roundtrip_failed');
            }
            if (count($actual)!==count($after)) throw new \DomainException('metadata_roundtrip_failed');
        }
        return ['entry'=>'OPF sidecar','before'=>$before,'after'=>$after,'modified'=>$before!==$after];
    }

    public function prepare(string $path,array $item,array $fields,?array $portable=null,bool $inspect=false): array {
        if (!array_is_list($fields) || (!$fields && !$portable) || array_diff($fields,[...self::editedSyncFields(),...(!empty($item['_historicalFields']) ? ['subtitle','genres'] : []),'classifications',...(!empty($item['_managedShelf']) ? ['series','subtitle','genres'] : [])]) || count($fields)!==count(array_unique($fields))) throw new \InvalidArgumentException('fields');
        $zip=new ZipArchive();if ($zip->open($path,$inspect ? ZipArchive::RDONLY : 0)!==true) throw new \DomainException('unsupported_epub');
        try {
            [$opf,$doc,$xp,$metadata,$entries]=$this->package($zip);[$before,$after]=$this->edit($doc,$xp,$metadata,$item,$fields,$portable);
            if ($inspect) {
                if ($portable !== null) throw new \InvalidArgumentException('unsupported_preview');
                return ['entry'=>$opf,'before'=>$before,'after'=>$after,'modified'=>$before!==$after];
            }
            if ($portable !== null) {
                $nodes=$xp->query('/opf:package/opf:metadata/opf:meta[@name="ebooksorter:bibliography" or @property="ebooksorter:bibliography"]');
                if ($nodes->length > 1) throw new ComplexMetadataException('classifications');
                $node=$nodes->item(0);
                $raw=$node ? ($node->hasAttribute('name') ? $node->getAttribute('content') : $node->textContent) : '{}';
                $bibliography=ProviderPatch::mergeBibliography($raw,$portable);
                if (!$node) {
                    $node=$doc->createElementNS(self::OPF,'meta');
                    $node->setAttribute('name','ebooksorter:bibliography');
                    $metadata->appendChild($node);
                }
                if ($node->hasAttribute('name')) $node->setAttribute('content',$bibliography);
                else $node->textContent=$bibliography;
            }
            if ($doc->documentElement->getAttribute('version')==='3.0') {
                $modified=$xp->query('/opf:package/opf:metadata/opf:meta[@property="dcterms:modified"]');
                $node=$modified->item(0) ?? $doc->createElementNS(self::OPF,'meta');$node->setAttribute('property','dcterms:modified');$node->textContent=gmdate('Y-m-d\TH:i:s\Z');if (!$node->parentNode) $metadata->appendChild($node);
            }
            $xml=$doc->saveXML();if (!is_string($xml) || strlen($xml)>2097152 || !$zip->addFromString($opf,$xml)) throw new \RuntimeException('staging_failed');
        } finally { if (!$zip->close()) throw new \RuntimeException('staging_failed'); }
        $verify=new ZipArchive();if ($verify->open($path,ZipArchive::CHECKCONS)!==true) throw new \RuntimeException('staging_failed');
        try {
            [$newPath,$doc2,$xp2,$unused2,$newEntries]=$this->package($verify);
            if ($newPath!==$opf || array_keys($entries)!==array_keys($newEntries)) throw new \RuntimeException('staging_failed');
            foreach ($entries as $name=>$value) if ($name!==$opf && $newEntries[$name]!==$value) throw new \RuntimeException('content_changed');
            if ($portable !== null) {
                $node=$xp2->query('/opf:package/opf:metadata/opf:meta[@name="ebooksorter:bibliography" or @property="ebooksorter:bibliography"]')->item(0);
                if (!$node || ($node->hasAttribute('name') ? $node->getAttribute('content') : $node->textContent) !== $bibliography) throw new \RuntimeException('metadata_roundtrip_failed');
                if (!empty($portable['classifications'])) {
                    $old=json_decode($raw,true);
                    foreach ($portable['classifications'] as $scheme=>$codes) $before[$scheme]=$old[$scheme] ?? [];
                    $afterClasses=array_intersect_key(json_decode($bibliography,true),$portable['classifications']);
                }
            }
            foreach ($after as $field=>$values) {
                if ($field === 'inheritedSubjects') {
                    $marker = $xp2->query('/opf:package/opf:metadata/opf:meta[@name="library:inheritedSubjects" or @property="library:inheritedSubjects"]')->item(0);
                    $actual = $marker ? InheritedSubjects::decode($marker->hasAttribute('name') ? $marker->getAttribute('content') : $marker->textContent) : [];
                } elseif ((!empty($item['_historicalFields']) && in_array($field,['subtitle','genres'],true)) || $field === 'series' || (!empty($item['_managedShelf']) && in_array($field,['seriesNumber','subtitle','genres'],true))) {
                    [$actual]=ShelfBookFields::edit($doc2,$xp2,$xp2->query('/opf:package/opf:metadata')->item(0),$field,$values);
                } elseif ($field === 'classifications' || isset(self::CLASSIFICATION_KEYS[$field])) {
                    [$actual]=$this->classifications($doc2,$xp2,$unused2,$values,$field);
                } elseif (isset(self::PERIODICAL[$field])) {
                    $name=self::PERIODICAL[$field];
                    $actual=array_map(static fn($n)=>$n->hasAttribute('name') ? $n->getAttribute('content') : $n->textContent,iterator_to_array($xp2->query('/opf:package/opf:metadata/opf:meta[@name="'.$name.'" or @property="'.$name.'"]')));
                } else                $actual=array_map(static fn($n)=>$n->textContent,iterator_to_array($xp2->query('/opf:package/opf:metadata/dc:'.(self::DC_NAMES[$field] ?? $field))));
                if ($actual!==$values) throw new \RuntimeException('metadata_roundtrip_failed');
            }
        } finally { $verify->close(); }
        if (filesize($path)>self::MAX_BYTES) throw new \LengthException('file_limit');
        if (isset($afterClasses)) $after+=$afterClasses;
        if ($portable !== null) {
            $records = static fn(string $json): array => array_map(static fn($record)=>json_encode($record, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR), json_decode($json,true)['provider_records'] ?? []);
            $before['provider_records'] = $records($raw);
            $after['provider_records'] = $records($bibliography);
        }
        return ['entry'=>$opf,'before'=>$before,'after'=>$after,'modified'=>$doc->documentElement->getAttribute('version')==='3.0'];
    }
}
