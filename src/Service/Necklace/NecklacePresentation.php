<?php
declare(strict_types=1);
namespace PS\Webservice\Service\Necklace;

use PS\Webservice\Facades\S3Service;

/** Called only after the cart/order or seller line has been authorized. */
final class NecklacePresentation
{
    public static function imageUrl(string $key): string
    {
        if (preg_match('/^generated-images\/necklace_[a-f0-9]{48}\.png$/D', $key)) {
            return 'https://www.dolcezampa.com/img/' . $key;
        }
        return S3Service::privateImageUrl($key);
    }

    public static function decorate(array $data): array
    {
        $preview = $data['preview'] ?? null;
        if (is_array($preview)) {
            $url = $preview['url'] ?? null;
            if (is_string($preview['storageKey'] ?? null)) {
                try { $url = self::imageUrl($preview['storageKey']); }
                catch (\Throwable $error) { /* Keep the private reference if signing is temporarily unavailable. */ }
            }
            $data['preview'] = ['id' => $preview['id'] ?? null, 'url' => $url];
        }
        return $data;
    }
}
