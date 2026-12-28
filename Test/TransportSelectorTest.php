<?php
declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\AdminApi\AdminApiConfig;
use PS\Webservice\Service\AdminApi\AdminApiOperation;
use PS\Webservice\Service\AdminApi\TransportSelector;

final class TransportSelectorTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new Container();
        Facade::clearResolvedInstances();
        $app->instance('cache', new Repository(new ArrayStore()));
        $app->instance('log', new Psr\Log\NullLogger());
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    private function configured(array $operations): AdminApiConfig
    {
        return new AdminApiConfig('https://shop.test', 'cid', 'sec', 'category_read', 'it-IT', null, 30, 5, $operations);
    }

    public function test_unconfigured_credentials_always_use_legacy(): void
    {
        $unconfigured = new AdminApiConfig(enabledOperations: ['products.get', 'categories.list']);
        $selector = new TransportSelector($unconfigured);

        self::assertFalse($selector->usesAdminApi(AdminApiOperation::ProductsGet));
        self::assertFalse($selector->usesAdminApi('products.get'));
        self::assertFalse($selector->usesAdminApi('categories.list'));
    }

    public function test_only_enabled_operations_use_admin_api(): void
    {
        $config = new AdminApiConfig('https://shop.test', 'cid', 'sec', 'category_read', 'it-IT', null, 30, 5, ['products.get', 'categories.list']);
        $selector = new TransportSelector($config);

        self::assertTrue($selector->usesAdminApi(AdminApiOperation::ProductsGet));
        self::assertTrue($selector->usesAdminApi('products.get'));
        self::assertTrue($selector->usesAdminApi(' PRODUCTS.GET '));
        self::assertTrue($selector->usesAdminApi(AdminApiOperation::CategoriesList));
        self::assertTrue($selector->usesAdminApi('categories.list'));
        self::assertFalse($selector->usesAdminApi(AdminApiOperation::ProductsList));
        self::assertFalse($selector->usesAdminApi('search.list'));
    }

    public function test_unknown_string_operation_returns_false_without_exceptions(): void
    {
        $selector = new TransportSelector($this->configured(['products.get']));

        self::assertFalse($selector->usesAdminApi('does.not.exist'));
    }

    public function test_rollback_by_removing_operation_from_configuration(): void
    {
        $enabled = new TransportSelector(new AdminApiConfig('https://shop.test', 'cid', 'sec', 'category_read', 'it-IT', null, 30, 5, ['products.get', 'categories.list']));
        self::assertTrue($enabled->usesAdminApi('products.get'));

        $rolledBack = new TransportSelector(new AdminApiConfig('https://shop.test', 'cid', 'sec', 'category_read', 'it-IT', null, 30, 5, ['categories.list']));
        self::assertFalse($rolledBack->usesAdminApi('products.get'));
        self::assertTrue($rolledBack->usesAdminApi('categories.list'));
    }
}
