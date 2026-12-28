<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/**
 * Admin API failure. The context must contain only safe metadata
 * (status, exception class, URL path, method): never bodies, secrets or tokens.
 */
class AdminApiException extends \RuntimeException
{
    /** @param array<string, mixed> $context safe metadata only */
    public function __construct(
        string $message,
        private readonly array $context = [],
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** @return array<string, mixed> */
    public function safeContext(): array
    {
        return $this->context;
    }
}