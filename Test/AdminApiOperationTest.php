<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\AdminApi\AdminApiOperation;

final class AdminApiOperationTest extends TestCase
{
    public function test_try_from_name_accepts_whitespace_and_case(): void
    {
        self::assertSame(AdminApiOperation::ProductsGet, AdminApiOperation::tryFromName('  PRODUCTS.GET '));
        self::assertSame(AdminApiOperation::CategoriesList, AdminApiOperation::tryFromName('Categories.List'));
        self::assertNull(AdminApiOperation::tryFromName('unknown.operation'));
        self::assertNull(AdminApiOperation::tryFromName(''));
    }

    public function test_expected_operations_exist(): void
    {
        $values = array_map(static fn (AdminApiOperation $op): string => $op->value, AdminApiOperation::cases());
        $expected = [
            'categories.get',
            'categories.list',
            'attributes.get',
            'feature_values.get',
            'product_images.list',
            'product_images.upload',
            'product_images.delete',
            'carriers.get',
            'carriers.list',
            'manufacturers.list',
            'combinations.get',
            'products.get',
            'products.list',
            'search.list',
        ];

        self::assertCount(14, AdminApiOperation::cases());
        foreach ($expected as $value) {
            self::assertContains($value, $values);
            self::assertSame($value, AdminApiOperation::tryFromName($value)?->value);
        }
    }
}
