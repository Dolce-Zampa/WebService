<?php
declare(strict_types=1);

namespace PS\Webservice\Http\Controller;

use PS\Webservice\Service\PS\Brand;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class BrandController extends Controller
{
    private Brand $brandService;

    public function __construct(Brand $brandService)
    {
        $this->brandService = $brandService;
    }

    public function brandList(Request $request, Response $response, array $argv): Response
    {
        $options = ['display' => 'full'];
        if (isset($argv['id_manufacturer'])) {
            $options['filter[id]'] = $argv['id_manufacturer'];
        }
        $category = $this->brandService->brandsList($options);

        if (is_null($category)) {
            return response([], 404);
        }

        return response($category->toArray());
    }

    public function monthlyTop(Request $request, Response $response): Response
    {
        $limit = (int) ($request->getQueryParams()['limit'] ?? 4);

        return response([
            'manufacturers' => $this->brandService->monthlyTop(max(1, min($limit, 50))),
        ]);
    }

    public function categoryList(Request $request, Response $response): Response
    {
        $categories = $this->brandService->categoriesList([ //FIXME: this should be in category controller
            'display' => 'full'
        ]);

        return response($categories->toArray());
    }

    public function getManufacturerReviews(Request $request, Response $response, array $argv): Response
    {
        $id = $argv['id_manufacturer'];
        $reviews = $this->brandService->getReviews((int) $id);

        if (is_null($reviews)) {
            return response([], 404);
        }

        return response($reviews);
    }
}
