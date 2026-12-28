<?php

declare(strict_types=1);

namespace PS\Webservice\Service\Withdrawal;

/** Authenticated encryption for declarations, delivery payloads and operational notes. */
final class WithdrawalCipher
{
    private string $key;

    public function __construct(string $applicationKey)
    {
        if ($applicationKey === '') throw new \RuntimeException('APP_KEY is required for withdrawal storage.');
        $this->key = hash('sha256', 'withdrawals:v1:' . $applicationKey, true);
    }

    public function seal(array $payload): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt(json_encode($payload, JSON_THROW_ON_ERROR), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($encrypted === false) throw new \RuntimeException('Unable to encrypt withdrawal.');
        return base64_encode($iv . $tag . $encrypted);
    }

    public function open(string $ciphertext): array
    {
        $data = base64_decode($ciphertext, true);
        if ($data === false || strlen($data) < 28) throw new \RuntimeException('Invalid withdrawal ciphertext.');
        $plain = openssl_decrypt(substr($data, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, substr($data, 0, 12), substr($data, 12, 16));
        if ($plain === false) throw new \RuntimeException('Unable to decrypt withdrawal.');
        return json_decode($plain, true, flags: JSON_THROW_ON_ERROR);
    }
}
