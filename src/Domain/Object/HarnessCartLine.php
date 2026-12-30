<?php
declare(strict_types=1);

namespace PS\Webservice\Domain\Object;

use PS\Webservice\Service\PS\HarnessQuoteException;

final class HarnessCartLine
{
    public static function applies(array $product): bool
    {
        return !empty($product['requires_harness_quote']) || isset($product['harness']);
    }

    /** Read a verified customization from the server cart. */
    public static function checkoutData(array $product): array
    {
        $harness = $product['harness'] ?? null;
        $net = $product['price_tax_excl'] ?? null;
        $grossTotal = $product['total_wt'] ?? null;
        if (!is_array($harness)
            || (int) ($product['id_customization'] ?? 0) <= 0
            || ($harness['productId'] ?? null) !== (int) ($product['id_product'] ?? 0)
            || ($harness['currency'] ?? null) !== 'EUR'
            || !is_string($harness['configurationHash'] ?? null)
            || !preg_match('/\A[a-f0-9]{64}\z/', $harness['configurationHash'])
            || !is_int($harness['amountEurCents'] ?? null) || $harness['amountEurCents'] <= 0
            || !is_numeric($net) || !is_finite((float) $net)
            || (int) round((float) $net * 100) !== $harness['amountEurCents']
            || !is_numeric($grossTotal) || !is_finite((float) $grossTotal) || (float) $grossTotal <= 0) {
            throw new HarnessQuoteException('harness_pricing_unavailable');
        }

        return ['configuration' => $harness, 'totalCents' => (int) round((float) $grossTotal * 100)];
    }
}
