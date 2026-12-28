<?php
declare(strict_types=1);

namespace PS\Webservice\Service\AdminApi;

/** Operation keys routable to the Admin API; enablement is controlled by PS_ADMIN_API_ENABLED_OPERATIONS. */
enum AdminApiOperation: string
{
    case CategoriesGet = 'categories.get';
    case CategoriesList = 'categories.list';
    case AttributesGet = 'attributes.get';
    case FeatureValuesGet = 'feature_values.get';
    case ProductImagesList = 'product_images.list';
    case ProductImagesUpload = 'product_images.upload';
    case ProductImagesDelete = 'product_images.delete';
    case CarriersGet = 'carriers.get';
    case CarriersList = 'carriers.list';
    case ManufacturersList = 'manufacturers.list';
    case CombinationsGet = 'combinations.get';
    case ProductsGet = 'products.get';
    case ProductsList = 'products.list';
    case SearchList = 'search.list';

    public static function tryFromName(string $name): ?self
    {
        return self::tryFrom(strtolower(trim($name)));
    }
}