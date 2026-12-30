<?php
declare(strict_types=1);
namespace OCA\Library\WriteBack;

final class PdfMetadataWriter {
    public static function prepare(string $path,array $patch,mixed $source=null): array {
        if (!function_exists('proc_open')) throw new \DomainException('unsupported_pdf');
        $input=tmpfile();
        if (!$input) throw new \RuntimeException('staging_failed');
        try {
            $requested=array_keys($patch['values']);
            $patch['diagnostics']=true;
            $patch['values']=(object)$patch['values'];
            $patch['classifications']=(object)$patch['classifications'];
            $data=json_encode($patch,JSON_THROW_ON_ERROR);
            if (strlen($data)>262144 || fwrite($input,$data)!==strlen($data) || !rewind($input)) throw new \LengthException('metadata_limit');
            $descriptors=[0=>$input,1=>['pipe','w'],2=>['file','/dev/null','w']];
            if ($source!==null) {
                if (empty($patch['inspect']) || empty($patch['catalogue'])) throw new \LogicException('Expected a read-only catalogue comparison');
                $descriptors[3]=$source;
                $path='/proc/self/fd/3';
            }
            $process=proc_open(['python3','-I','-B',dirname(__DIR__).'/Metadata/reader/'.(!empty($patch['catalogue']) ? 'sync_pdf.py' : 'write_pdf.py'),$path],
                $descriptors,$pipes);
            if (!is_resource($process)) throw new \RuntimeException('unsupported_pdf');
            try { $body=stream_get_contents($pipes[1],1048577); }
            finally { fclose($pipes[1]); $exit=proc_close($process); }
            $result=json_decode((string)$body,true);
            if ($exit!==0 || !isset($result['before'],$result['after'])) {
                $reason=$result['error'] ?? null;
                if ($reason==='complex_metadata' && in_array($result['field'] ?? null,$requested,true)) throw new ComplexMetadataException($result['field']);
                if ($reason==='protected_pdf' && in_array($result['detail'] ?? null,['pdf_encrypted','pdf_signature','pdf_permissions','pdf_active_form','pdf_unknown_form'],true)) throw new \DomainException($result['detail']);
                throw new \DomainException(in_array($reason,['complex_metadata','protected_pdf','content_changed','metadata_roundtrip_failed','metadata_limit','file_limit'],true) ? $reason : 'unsupported_pdf');
            }
            return $result;
        } finally { fclose($input); }
    }
}
