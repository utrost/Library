<?php
declare(strict_types=1);

namespace OCA\Library\Reader;

/** Portable, private annotations. Positions use UTF-16 offsets in the rendered chapter text. */
final class ReaderAnnotations {
    public const ADAPTER = 'library-annotations';

    public static function pdfMark(array $m,string $revision,string $id): array {
        return ['id'=>$id,'kind'=>'highlight','section'=>$m['page']-1,'start'=>0,'end'=>0,
            'revision'=>$revision,'quote'=>$m['text'],'note'=>$m['note'],'rects'=>$m['rects']];
    }

    /** Old PDF previews stored a separate collection per edition. Adopt on the first explicit edit. */
    public static function read(ReadingStateStore $store,string $uid,int $item,string $revision,bool $pdf): array {
        $state=$store->read($uid,$item,self::ADAPTER);
        $entries=$state['events'][0]['locator']['entries'] ?? [];
        if ($pdf && !$state['stored']) {
            $legacy=$store->read($uid,$item,'pdf-marks-'.substr($revision,0,22));
            foreach ($legacy['events'][0]['locator']['marks'] ?? [] as $i=>$mark) {
                $id=substr(hash('sha256',$legacy['version'].':'.$i),0,32);
                $entries[]=self::pdfMark($mark,$revision,$id);
            }
        }
        return ['version'=>$state['version'],'entries'=>$entries];
    }

    public static function validate(array $entries): array {
        if (!array_is_list($entries) || count($entries) > 128 || strlen(json_encode($entries, JSON_THROW_ON_ERROR)) > 48000) {
            throw new \LengthException();
        }
        $ids = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || count($entry) !== 8 + (int)isset($entry['rects']) + (int)array_key_exists('external', $entry)
                || !is_string($entry['id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $entry['id']) || isset($ids[$entry['id']])
                || !in_array($entry['kind'] ?? '', ['bookmark', 'highlight', 'note'], true)
                || !is_string($entry['revision'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $entry['revision'])
                || !is_int($entry['section'] ?? null) || $entry['section'] < 0 || $entry['section'] > 1000000
                || !is_int($entry['start'] ?? null) || !is_int($entry['end'] ?? null)
                || $entry['start'] < 0 || $entry['end'] < $entry['start'] || $entry['end'] > 4194304
                || !is_string($entry['quote'] ?? null) || mb_strlen($entry['quote']) > 4000
                || !is_string($entry['note'] ?? null) || mb_strlen($entry['note']) > 2000) {
                throw new \InvalidArgumentException();
            }
            if (array_key_exists('external', $entry)) {
                RustReaderAnnotationImport::validateProvenance($entry['external']);
                if (isset($entry['rects']) || $entry['start'] !== 0 || $entry['end'] !== 0) {
                    throw new \InvalidArgumentException();
                }
            }
            if (isset($entry['rects'])) {
                $rects=$entry['rects'];
                if (!is_array($rects) || !array_is_list($rects) || !$rects || count($rects)>64) throw new \InvalidArgumentException();
                foreach ($rects as $rect) {
                    if (!is_array($rect) || !array_is_list($rect) || count($rect)!==4) throw new \InvalidArgumentException();
                    foreach ($rect as $v) if ((!is_int($v) && !is_float($v)) || !is_finite($v) || abs($v)>10000000) throw new \InvalidArgumentException();
                }
            }
            $ids[$entry['id']] = true;
        }
        return $entries;
    }
}
