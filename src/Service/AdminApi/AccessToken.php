<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/** OAuth2 access token value object; the raw token is never exposed in debug output. */
final class AccessToken
{
    public function __construct(
        private readonly string $token,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly string $scope,
    ) {
    }

    public function token(): string
    {
        return $this->token;
    }

    public function isExpired(\DateTimeImmutable $now, int $marginSeconds = 60): bool
    {
        return $this->expiresAt->getTimestamp() <= $now->getTimestamp() + $marginSeconds;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'token' => '[redacted]',
            'expiresAt' => $this->expiresAt->format(\DateTimeInterface::ATOM),
            'scope' => $this->scope,
        ];
    }
}