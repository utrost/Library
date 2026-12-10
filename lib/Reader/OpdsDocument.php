<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

use XMLWriter;

/** OPDS 1.2 Atom feeds for reading clients. Every link carries the instance's configured base path. */
final class OpdsDocument {
    public static function type(bool $books): string {
        return 'application/atom+xml;profile=opds-catalog;kind=' . ($books ? 'acquisition' : 'navigation');
    }

    private static function writer(string $name, string $ns): XMLWriter {
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->startDocument('1.0','UTF-8');
        $xml->startElementNS(null,$name,$ns);
        return $xml;
    }

    private static function text(string $value): string {
        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',$value) ?? '';
    }

    private static function link(XMLWriter $xml, string $rel, string $href, ?string $type = null, ?string $title = null): void {
        $xml->startElement('link');
        $xml->writeAttribute('rel',$rel);
        $xml->writeAttribute('href',$href);
        if ($title !== null) $xml->writeAttribute('title', $title);
        if ($type !== null) $xml->writeAttribute('type',$type);
        $xml->endElement();
    }

    public static function feed(array $feed, string $root, string $search): string {
        $xml = self::writer('feed','http://www.w3.org/2005/Atom');
        $generated = gmdate('c');
        $xml->writeElement('id',$feed['self']);
        $xml->writeElement('title',self::text($feed['title']));
        $xml->writeElement('updated',$generated);
        $xml->startElement('author');
        $xml->writeElement('name','Library');
        $xml->endElement();
        self::link($xml,'self',$feed['self'],self::type($feed['acquisition']));
        self::link($xml,'start',$root,self::type(false));
        self::link($xml,'search',$search,'application/opensearchdescription+xml');
        self::link($xml, 'search', $feed['searchTemplate'], 'application/atom+xml', $feed['searchLabel']);
        if ($feed['next']) self::link($xml,'next',$feed['next'],self::type($feed['acquisition']));
        foreach ($feed['entries'] as $entry) {
            $xml->startElement('entry');
            $xml->writeElement('id',$entry['url']);
            $xml->writeElement('title',self::text($entry['title']));
            $xml->writeElement('updated',empty($entry['updated']) ? $generated : gmdate('c',$entry['updated']));
            if (isset($entry['mime'])) {
                if ($entry['author'] !== '') {
                    $xml->startElement('author');
                    $xml->writeElement('name',self::text($entry['author']));
                    $xml->endElement();
                }
                if ($entry['publisher'] !== '') $xml->writeElementNS('dcterms','publisher','http://purl.org/dc/terms/',self::text($entry['publisher']));
                self::link($xml,'http://opds-spec.org/acquisition',$entry['url'],$entry['mime']);
                self::link($xml,'http://opds-spec.org/image/thumbnail',$entry['cover']);
            } else {
                self::link($xml,'subsection',$entry['url'],self::type($entry['acquisition']));
            }
            $xml->endElement();
        }
        $xml->endDocument();
        return $xml->outputMemory();
    }

    public static function search(string $template): string {
        $xml = self::writer('OpenSearchDescription','http://a9.com/-/spec/opensearch/1.1/');
        $xml->writeElement('ShortName','Library');
        $xml->writeElement('Description','Library catalogue');
        $xml->startElement('Url');
        $xml->writeAttribute('type',self::type(true));
        $xml->writeAttribute('template',$template);
        $xml->endDocument();
        return $xml->outputMemory();
    }
}
