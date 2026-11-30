<?php

namespace App\Pixelforge;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A non-2xx answer from Pixelforge, parsed from its error body:
 * {"error": {"type": "...", "code": "...", "message": "..."}}.
 */
class PixelforgeException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error');
        $error = is_array($error) ? $error : [];

        $code = $error['code'] ?? null;
        $message = $error['message'] ?? null;
        $retryAfter = $response->header('Retry-After');

        return new self(
            status: $response->status(),
            errorCode: is_string($code) ? $code : 'http_'.$response->status(),
            message: is_string($message) ? $message : 'Pixelforge returned HTTP '.$response->status().'.',
            retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null,
        );
    }

    public function isServerError(): bool
    {
        return $this->status >= 500;
    }
}
