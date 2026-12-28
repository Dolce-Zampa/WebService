<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/** Raw Admin API HTTP response; callers (future adapters) decide how to map each status. */
final class AdminApiResponse
{
    /** @param array<string, mixed> $headers */
    public function __construct(
        private readonly int $statusCode,
        private readonly string $body,
        private readonly array $headers = [],
    ) {
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** @return array<string, mixed> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    public function failed(): bool
    {
        return $this->statusCode >= 300;
    }

    /**
     * Decoded JSON body; null when the body is empty.
     *
     * @throws AdminApiException when the body is not valid JSON (message never includes the body).
     */
    public function json(): mixed
    {
        if (trim($this->body) === '') {
            return null;
        }
        $decoded = json_decode($this->body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new AdminApiException('Invalid JSON response from Admin API', ['status' => $this->statusCode]);
        }
        return $decoded;
    }

    /**
     * JSON body as array; empty array when the body is empty or not a JSON object/array.
     *
     * @return array<mixed>
     */
    public function toArray(): array
    {
        $decoded = $this->json();
        return is_array($decoded) ? $decoded : [];
    }
}