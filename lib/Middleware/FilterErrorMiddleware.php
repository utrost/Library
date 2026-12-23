<?php
declare(strict_types=1);
namespace OCA\Library\Middleware;

use OCA\Library\Exception\InvalidFilterRule;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Middleware;

final class FilterErrorMiddleware extends Middleware {
    public function afterException($controller, $methodName, \Exception $exception) {
        if ($exception instanceof InvalidFilterRule) return new JSONResponse(['error' => $exception->getMessage()], 400);
        throw $exception;
    }
}
