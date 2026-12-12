<?php
declare(strict_types=1);
namespace OCA\Library\Http;

use OCP\AppFramework\Http\{Response,ICallbackResponse,IOutput};

final class AnnotatedPdfResponse extends Response implements ICallbackResponse {
    /** PHP removes the private temporary file when the response releases its handle. */
    public function __construct(private mixed $stream) {
        parent::__construct();
        rewind($stream);
        $this->addHeader('Content-Type','application/pdf');
        $this->addHeader('Content-Disposition','attachment; filename="annotated-copy.pdf"');
        $this->addHeader('Content-Length',(string)fstat($stream)['size']);
        $this->addHeader('Cache-Control','private, no-store');
        $this->addHeader('X-Content-Type-Options','nosniff');
    }

    public function callback(IOutput $output): void {
        try {
            while (!connection_aborted() && ($chunk=fread($this->stream,65536))!==false && $chunk!=='') $output->setOutput($chunk);
        } finally { fclose($this->stream); }
    }
}
