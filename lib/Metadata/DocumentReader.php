<?php
declare(strict_types=1);

namespace OCA\Library\Metadata;

use OCP\Files\File;

/** The PDF library needs seekable input. Stage through the user's Nextcloud file stream. */
final class DocumentReader {
    private const MAX_BYTES = 268435456;
    private const MAX_OUTPUT_BYTES = 1048576;

    public static function pdf(File $file,bool $managed=false): ?array {
        return self::inspect($file,$managed ? 'managed':'catalogue');
    }

    public static function quality(File $file, bool $review = false, array $pages = []): array {
        $profile = self::inspect($file, $review ? 'review' : 'quality', $pages);
        if (!$profile || isset($profile['error']) || !isset($profile['samples'])) {
            throw new \DomainException($profile['error'] ?? 'assessment_unavailable');
        }
        return $profile;
    }

    private static function inspect(File $file, string $mode = 'catalogue', array $pages = []): ?array {
        if (!function_exists('proc_open') || !method_exists($file,'fopen')) return null;
        $large = $file->getSize() > self::MAX_BYTES;
        $structured=in_array($mode,['catalogue','managed'],true);
        if ($large && (!$structured || $file->getSize()>2155872256 || !$file->isReadable()
            || !$file->getStorage()->isLocal() || $file->isEncrypted())) return null;
        $input = $large ? $file->fopen('rb') : tmpfile();
        if (!is_resource($input)) return null;
        $native=null;
        try {
            if ($large) {
                $archives=\OCP\Server::get(\OCA\Library\Service\ArchiveCoverService::class);
                $native=$archives->openLocalEquivalent($file,$input,existingDescriptorOnly:true);
                if (!$native && stream_get_meta_data($input)['wrapper_type']!=='plainfile') return null;
                $stat=fstat($input);
                if (!$stat || $stat['size']!==$file->getSize() || !stream_get_meta_data($input)['seekable']) return null;
                $path='/proc/self/fd/3';
            } else {
                $source=$file->fopen('rb');
                if (!is_resource($source)) return null;
                try {
                    $bytes=stream_copy_to_stream($source,$input,self::MAX_BYTES+1);
                    if ($bytes===false || $bytes>self::MAX_BYTES || !fflush($input)) return null;
                } finally { fclose($source); }
                $path=stream_get_meta_data($input)['uri'];
            }
            $command = ['python3','-I','-B',__DIR__.'/reader/document.py','--catalogue','--format','pdf',$path];
            if ($mode==='managed') $command[]='--managed';
            if (!$structured) {
                $path = stream_get_meta_data($input)['uri'];
                $command = ['python3','-I','-B',__DIR__.'/reader/ocr_quality.py',$path,$mode];
                if ($pages) $command[] = implode(',', array_map('intval',$pages));
            }
            $process = proc_open($command, [0=>['file','/dev/null','r'], 1=>['pipe','w'], 2=>['file','/dev/null','w']] + ($large ? [3=>$native ?? $input] : []), $pipes);
            if (!is_resource($process)) return null;
            try {
                stream_set_blocking($pipes[1], false);
                $output = '';
                $deadline = microtime(true) + ($structured ? 15 : 30);
                while (!feof($pipes[1])) {
                    $read = [$pipes[1]];
                    $write = $except = null;
                    if (microtime(true) >= $deadline || stream_select($read, $write, $except, 0, 200000) === false) return null;
                    $chunk = fread($pipes[1], 8192);
                    if ($chunk === false || strlen($output) + strlen($chunk) > self::MAX_OUTPUT_BYTES) return null;
                    $output .= $chunk;
                }
                $result = json_decode($output, true);
                if (!$structured && is_array($result)) $result['sha256'] = hash_file('sha256',$path);
                return is_array($result) ? $result : null;
            } finally {
                fclose($pipes[1]);
                if (proc_get_status($process)['running']) proc_terminate($process, 9);
                proc_close($process);
            }
        } finally {
            if (is_resource($native)) fclose($native);
            fclose($input);
        }
    }
}
