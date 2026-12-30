<?php

require_once __DIR__ . '/MlabNecklacePricing.php';

/** Native line identity and price hook. Only trusted server code may write impacts. */
final class MlabNecklacePriceImpact
{
    public static function install()
    {
        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'webserviceapi_necklace_price` (
            `id_customization` INT UNSIGNED NOT NULL,
            `id_shop` INT UNSIGNED NOT NULL,
            `id_cart` INT UNSIGNED NOT NULL,
            `id_product` INT UNSIGNED NOT NULL,
            `id_product_attribute` INT UNSIGNED NOT NULL,
            `supplement_cents` INT UNSIGNED NOT NULL,
            PRIMARY KEY (`id_customization`),
            KEY `cart_shop` (`id_cart`, `id_shop`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4');
    }

    /** DZ-257 calls this after validating the customization and loading the shop catalog. */
    public static function save(Cart $cart, $productId, $combinationId, $customizationId, array $catalog, array $charmIds)
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '<')) {
            throw new RuntimeException('Necklace pricing requires PrestaShop 9 or later.');
        }
        require_once __DIR__ . '/MlabFactoryCartNotes.php';
        if ((int) $customizationId <= 0 || (int) $cart->id <= 0 || (int) $cart->id_shop <= 0) {
            throw new InvalidArgumentException('A saved cart customization is required.');
        }
        MlabFactoryCartNotes::assertOwned($cart, $productId, $combinationId, $customizationId);
        $quote = MlabNecklacePricing::quote($catalog, $charmIds, 0);
        $saved = Db::getInstance()->insert('webserviceapi_necklace_price', [
            'id_customization' => (int) $customizationId, 'id_shop' => (int) $cart->id_shop,
            'id_cart' => (int) $cart->id, 'id_product' => (int) $productId,
            'id_product_attribute' => (int) $combinationId, 'supplement_cents' => $quote['supplementCents'],
        ], false, true, Db::REPLACE);
        if (!$saved) {
            throw new RuntimeException('Unable to persist necklace price impact.');
        }
        // PrestaShop caches prices by customization. Invalidate after every write.
        Product::flushPriceCache();
    }

    public static function apply(array $params)
    {
        if (!empty($params['only_reduc']) || empty($params['id_customization']) || empty($params['id_cart'])
            || version_compare(_PS_VERSION_, '9.0.0', '<')) {
            return;
        }
        $row = Db::getInstance()->getRow('SELECT n.supplement_cents FROM `' . _DB_PREFIX_ . 'webserviceapi_necklace_price` n
            INNER JOIN `' . _DB_PREFIX_ . 'customization` c ON c.id_customization = n.id_customization
                AND c.id_cart = n.id_cart AND c.id_product = n.id_product AND c.id_product_attribute = n.id_product_attribute
            WHERE n.id_customization = ' . (int) $params['id_customization'] . '
            AND n.id_shop = ' . (int) $params['id_shop'] . ' AND n.id_cart = ' . (int) $params['id_cart'] . '
            AND n.id_product = ' . (int) $params['id_product'] . ' AND n.id_product_attribute = ' . (int) $params['id_product_attribute']);
        if (!$row) {
            return;
        }
        // EUR is the configured customer price. Delegate conversion and tax to core.
        $euro = Currency::getIdByIsoCode('EUR');
        if (!$euro) {
            throw new RuntimeException('EUR currency is required for necklace pricing.');
        }
        $amount = Tools::convertPriceFull((int) $row['supplement_cents'] / 100, new Currency((int) $euro), new Currency((int) $params['id_currency']));
        if (empty($params['use_tax'])) {
            $taxManager = TaxManagerFactory::getManager($params['address'], Product::getIdTaxRulesGroupByIdProduct((int) $params['id_product'], $params['context']));
            $amount = $taxManager->getTaxCalculator()->removeTaxes($amount);
        }
        // This hook runs after product/group reductions. Quantity is applied by core.
        $params['price'] = max(0, $params['price']) + $amount;
    }
}
