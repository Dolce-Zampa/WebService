<?php
declare(strict_types=1);

namespace PS\Webservice\Service\PS;

/** Only fixed public errors are mapped from the internal module response. */
final class HarnessQuoteException extends \RuntimeException
{
    private const ERRORS = [
        'invalid_harness_configuration' => [422, 'Invalid harness color or measurements.'],
        'harness_outside_tariff' => [422, 'The total exceeds the 260 cm harness tariff limit.'],
        'harness_product_unavailable' => [404, 'Product not found.'],
        'harness_quote_invalid' => [409, 'A valid harness quote is required.'],
        'harness_currency_unavailable' => [409, 'Harness prices require an EUR cart.'],
        'harness_pricing_unavailable' => [503, 'Pricing is not configured for this harness.'],
    ];

    public function __construct(public readonly string $errorCode)
    {
        [$status, $message] = self::ERRORS[$errorCode] ?? self::ERRORS['harness_pricing_unavailable'];
        parent::__construct($message, $status);
    }

    public static function fromModule(array $body, int $status): ?self
    {
        $code = $body['error']['details']['code'] ?? null;
        return is_string($code) && isset(self::ERRORS[$code]) && self::ERRORS[$code][0] === $status
            ? new self($code) : null;
    }

    public function payload(): array
    {
        return ['error' => $this->getMessage(), 'code' => $this->errorCode];
    }
}
