<?php

declare(strict_types=1);

namespace DeeplSrtTranslator;

/**
 * Base exception for every DeepL API failure.
 *
 * The HTTP status is preserved in $statusCode (0 for transport errors) and
 * DeepL's X-Trace-ID response header in $traceId so failures can be quoted
 * in support tickets.
 */
class DeeplException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?string $traceId = null,
    ) {
        parent::__construct($message);
    }

    public function isAuthError(): bool
    {
        return $this->statusCode === 401 || $this->statusCode === 403;
    }

    public function isRetryableStatus(): bool
    {
        return in_array($this->statusCode, [429, 529, 500, 503, 504], true);
    }

    /**
     * Build the exception for a non-retryable HTTP error response.
     * Error bodies use {"message": ...} or (edge infrastructure) {"error": {"message": ...}}.
     */
    public static function forStatus(int $status, string $message, ?string $traceId): self
    {
        $label = match (true) {
            $status === 401 || $status === 403 => 'authorization failed',
            $status === 404 => 'not found',
            $status === 413 => 'request too large (split the payload into smaller batches)',
            $status === 429 || $status === 529 => 'rate limited',
            $status >= 500 => 'server error',
            default => 'request rejected',
        };

        $suffix = $traceId !== null && $traceId !== '' ? sprintf(' (trace %s)', $traceId) : '';

        return new self(sprintf('DeepL API %s: %s%s', $label, $message !== '' ? $message : 'no detail given', $suffix), $status, $traceId);
    }
}
