<?php
/** Disposable PHP auto_prepend_file. Only explicitly tagged benchmark requests record counters. */
function largeReaderLog(string $kind, int $bytes = 0): void {
    $id = $_SERVER['HTTP_X_LIBRARY_LARGE_PROBE'] ?? '';
    if (!preg_match('/^[a-z0-9-]{1,80}$/D', $id)) return;
    $row = ['trial'=>$id, 'time'=>microtime(true), 'kind'=>$kind, 'bytes'=>$bytes,
        'phpPeak'=>memory_get_peak_usage(true)];
    file_put_contents('/tmp/library-large-reader.jsonl', json_encode($row)."\n", FILE_APPEND | LOCK_EX);
}
final class LargeReaderTransfer extends php_user_filter {
    private int $bytes = 0;
    private float $reported = 0;
    public function filter($in, $out, &$consumed, bool $closing): int {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;
            $this->bytes += $bucket->datalen;
            stream_bucket_append($out,$bucket);
        }
        $now = microtime(true);
        if ($this->bytes && ($closing || $now - $this->reported >= 0.025)) {
            largeReaderLog('dav-source', $this->bytes);
            $this->bytes = 0;
            $this->reported = $now;
        }
        return PSFS_PASS_ON;
    }
    public function onClose(): void {
        if ($this->bytes) largeReaderLog('dav-source', $this->bytes);
    }
}
if (isset($_SERVER['HTTP_X_LIBRARY_LARGE_PROBE'])) {
    stream_filter_register('library.large.reader', LargeReaderTransfer::class);
    register_shutdown_function(static fn() => largeReaderLog('request'));
}
