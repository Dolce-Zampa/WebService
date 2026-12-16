<?php
declare(strict_types=1);

namespace PS\Webservice\Domain\Models\PS\Products;

use PS\Webservice\Domain\Models\PS\PsTable;

class ProductConfigurator extends PsTable
{
    protected $table = 'webserviceapi_configurator';
    protected $primaryKey = 'id_product';

    protected $fillable = [
        'id_product',
        'name',
        'price',
    ];

    /** Return only the active configuration of the requested product and shop. */
    public static function activeForShop(int $productId, int $shopId): ?array
    {
        $row = self::query()->where('id_product', $productId)->where('id_shop', $shopId)->where('active', 1)->first(['json']);
        if ($row === null) {
            return null;
        }
        $decoded = json_decode($row->json, true);
        // Module assets are distributed separately. Mirror the public read default
        // for older rows that predate normalization at save time.
        if (is_array($decoded) && ($decoded['type'] ?? null) === 'necklace' && !array_key_exists('nameMaxLength', $decoded)) {
            $decoded['nameMaxLength'] = 20;
        }
        return is_array($decoded) ? $decoded : null;
    }

}
