<?php
declare(strict_types=1);

use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use PS\Webservice\Http\Controller\BrandController;
use PS\Webservice\Service\PS\Brand;
use Slim\Factory\AppFactory;
use Slim\Http\ServerRequest;
use Slim\Psr7\Factory\ServerRequestFactory;

final class BrandControllerTest extends TestCase
{
    public function testListWithoutIdReturnsAllManufacturers(): void
    {
        $this->checkList('/api/manufacturers', ['display' => 'full'], [
            ['id' => 11, 'name' => 'Primo artigiano'],
            ['id' => 25, 'name' => 'Secondo artigiano'],
        ]);
    }

    public function testDetailKeepsTheManufacturerIdFilter(): void
    {
        $this->checkList('/api/manufacturers/11', ['display' => 'full', 'filter[id]' => '11'], [
            ['id' => 11, 'name' => 'Primo artigiano'],
        ]);
    }

    public function testEmptyListReturnsAnEmptySuccessfulResponse(): void
    {
        $this->checkList('/api/manufacturers', ['display' => 'full'], []);
    }

    private function checkList(string $path, array $options, array $manufacturers): void
    {
        $service = $this->getMockBuilder(Brand::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['brandsList'])
            ->getMock();
        $service->expects(self::once())->method('brandsList')
            ->with($options)->willReturn(new Collection($manufacturers));

        $controller = new BrandController($service);
        $app = AppFactory::create();
        $app->get('/api/manufacturers', [$controller, 'brandList']);
        $app->get('/api/manufacturers/{id_manufacturer}', [$controller, 'brandList']);

        $request = new ServerRequest((new ServerRequestFactory())->createServerRequest('GET', $path));
        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['success' => true, 'data' => $manufacturers], json_decode((string) $response->getBody(), true));
    }
}
