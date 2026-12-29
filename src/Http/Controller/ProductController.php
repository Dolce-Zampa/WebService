<?php
declare(strict_types=1);

namespace PS\Webservice\Http\Controller;

use Illuminate\Support\Facades\Log;
use PS\Webservice\Domain\Entities\ProductEntity;
use PS\Webservice\Domain\Models\PS\Orders\Order;
use PS\Webservice\Domain\Models\PS\Products\Product;
use PS\Webservice\Domain\Models\PS\Products\ProductReviews;
use PS\Webservice\Domain\Object\Filter;
use PS\Webservice\Facades\S3Service;
use PS\Webservice\Http\Controller\Controller;
use PS\Webservice\Service\ElkService;
use PS\Webservice\Service\OpenAIService;
use PS\Webservice\Service\PS\Product as ProductService;
use PS\Webservice\Service\Promotions\PromotionService;
use PS\Webservice\Traits\PaginationTrait;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ProductController extends Controller
{
    use PaginationTrait;

    private ProductService $productService;
    private PromotionService $promotionService;
    private ElkService $elkService;

    private OpenAIService $openAIService;

    public function __construct(ProductService $productService, PromotionService $promotionService, ElkService $elkService, OpenAIService $openAIService)
    {
        $this->productService = $productService;
        $this->promotionService = $promotionService;
        $this->elkService = $elkService;
        $this->openAIService = $openAIService;
    }

    public function productList(Request $request, Response $response)
    {
        $pagination = $this->getPaginationParams($request->getQueryParams());
        $totalProducts = $this->productService->countProducts();

        $productList = $this->productService->productsList([
            'display' => 'full',
            'sort' => 'id_DESC',
            'limit' => $pagination['per_page'],
            'page' => $pagination['page']
        ]);

        $response = $this->paginatedResponse(
            $productList->toArray(),
            $pagination['page'],
            $pagination['per_page'],
            $totalProducts
        );
    }

    public function necklaceQuote(Request $request, Response $response, array $args): Response
    {
        $productId = filter_var($args['id_product'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $input = $request->getParsedBody();
        if ($productId === false || !is_array($input)) {
            return response(['code' => 'invalid_necklace_configuration', 'error' => 'Richiesta collana non valida.'], 422)
                ->withHeader('Cache-Control', 'private, no-store, max-age=0');
        }
        try {
            return response($this->productService->quoteNecklace($productId, $input))
                ->withHeader('Cache-Control', 'private, no-store, max-age=0');
        } catch (\PS\Webservice\Service\PS\NecklaceQuoteException $exception) {
            return response($exception->payload(), $exception->getCode())
                ->withHeader('Cache-Control', 'private, no-store, max-age=0');
        }
    }

    public function harnessQuote(Request $request, Response $response, array $args): Response
    {
        $productId = filter_var($args['id_product'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $selection = $request->getParsedBody();
        if ($productId === false || !is_array($selection)) {
            return response(['error' => 'Invalid harness request.', 'code' => 'invalid_harness_configuration'], 422)
                ->withHeader('Cache-Control', 'no-store');
        }
        try {
            return response(['quote' => $this->productService->quoteHarness($productId, $selection)])
                ->withHeader('Cache-Control', 'no-store');
        } catch (\PS\Webservice\Service\PS\HarnessQuoteException $error) {
            return response($error->payload(), $error->getCode())->withHeader('Cache-Control', 'no-store');
        }
    }

    public function featuredProducts(Request $request, Response $response)
    {
        $featuredProducts = $this->productService->getFeaturedProducts();


        return response([
            'success' => true,
            'data' => $featuredProducts->toArray()
        ]);
    }

    /**
     * Retrive a category page products
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function productByCategory(Request $request, Response $response)
    {
        $queryParams = $request->getQueryParams();

        $category = $queryParams['category'] ?? null;
        $manufacturer = $queryParams['manufacturer'] ?? null;
        $filters = $queryParams['filters'] ?? [];

        if (!$category && !$manufacturer) {
            return response([
                'success' => false,
                'message' => 'Category or Manufacturer query parameter is required'
            ], 400);
        }
        $pagination = $this->getPaginationParams($queryParams);

        //fix provvisoria perchè non riusciamo a recuperare i prodotti se sono filtrati
        if ($filters && is_array($filters) && count($filters) > 0) {
            $pagination['per_page'] = 30; // Set a high limit to retrieve all products
        }

        $paginationOptions = [
            'limit' => $pagination['per_page'],
            'page' => $pagination['page'],
        ];
        $filter = new Filter($filters);
        $sort = $queryParams['sort_by'] ?? 'id_DESC';

        [$products, $countParam] = $this->resolveProductsAndCountParam(
            $category,
            $manufacturer,
            $paginationOptions,
            $sort,
            $filter
        );

        $totalProducts = $this->productService->countProducts($countParam);
        $paginatedData = $this->paginatedResponse(
            $products->toArray(),
            $pagination['page'],
            $pagination['per_page'],
            $totalProducts
        );

        $firstCategory = (int) (explode('|', $category ?? '')[0] ?? 0);
        $paginatedData['filters'] = [];
        if ($firstCategory >= 0) {
            $paginatedData['filters'] = $this->productService->buildFiltersProducts($firstCategory)?->toArray();
        }

        return response([
            'products' => $paginatedData['data'],
            'pagination' => $paginatedData['pagination'],
            'filters' => $paginatedData['filters'],
        ]);
    }

    private function resolveProductsAndCountParam(
        ?string $category,
        ?string $manufacturer,
        array $paginationOptions,
        string $sort = 'date_add_DESC',
        ?Filter $filter = null
    ): array {
        if ($manufacturer === null) {
            return [
                $this->productService->getProductByCategory($category, $paginationOptions, $sort, $filter),
                ['filter[id_category_default]' => "[$category]"],
            ];
        }

        return [
            $this->productService->getProductByManufacture($manufacturer, $category, $paginationOptions, $sort, $filter),
            ['filter[id_manufacturer]' => "[$manufacturer]"]
        ];
    }

    public function productDetail(Request $request, Response $response, array $args)
    {
        $slug = $args['slug'] ?? null;
        if (!$slug) {
            return response([
                'success' => false,
                'message' => 'Product slug is required'
            ], 400);
        }

        if (in_array(strtolower($slug), ['undefined', 'null'], true)) {
            return response(['success' => false, 'message' => 'Product not found'], 404);
        }

        $productDetail = $this->productService->getProductDetail($slug);
        if (!$productDetail) {
            return response([
                'success' => false,
                'message' => 'Product not found'
            ], 404);
        }

        return response($productDetail->withFeatures()->toArray());
    }

    public function productById(Request $request, Response $response, array $args)
    {
        $id = isset($args['id_product']) ? (int) $args['id_product'] : null;
        if (!$id || $id <= 0) {
            return response([
                'success' => false,
                'message' => 'Product ID is required'
            ], 400);
        }

        $productDetail = $this->productService->getCompleteProductById($id);
        if (!$productDetail) {
            return response([
                'success' => false,
                'message' => 'Product not found'
            ], 404);
        }

        return response($productDetail->withFeatures()->toArray());
    }

    public function productsRelated(Request $request, Response $response, array $args)
    {
        $id = $args['id_product'] ?? null;
        if (!$id) {
            return response([
                'success' => false,
                'message' => 'Product ID is required'
            ], 400);
        }

        // $relatedProducts = $this->productService->getRelatedProducts((int) $id);
        return response([
            'success' => true,
            'data' => []
        ]);
    }

    public function searchProducts(Request $request, Response $response)
    {
        $query = $request->getQueryParams()['q'] ?? null;
        if (!$query) {
            return response([
                'success' => false,
                'message' => 'Search query parameter "q" is required'
            ], 400);
        }

        try {
            $searchResults = $this->elkService->searchProductsByName($query);
        } catch (\Throwable $e) {
            Log::warning("Elasticsearch search failed for query '{$query}': " . $e->getMessage());
            $searchResults = $this->productService->searchProducts($query);
        }

        return response($searchResults->toArray());
    }

    public function featuredPromotions(Request $request, Response $response)
    {
        $queryParams = $request->getQueryParams();
        $position = isset($queryParams['position']) && is_string($queryParams['position']) ? trim($queryParams['position']) : null;
        $limit = isset($queryParams['limit']) ? (int) $queryParams['limit'] : 6;
        $promotionsSponsorized = $this->promotionService->getActiveSponsoredProducts($position, $limit);
        $promotionsProducts = $this->productService->getFeaturedProducts();

        return response([
            'success' => true,
            'data' => array_merge($promotionsSponsorized->toArray(), $promotionsProducts->toArray())
        ]);
    }

    public function recordPromotionClick(Request $request, Response $response, array $args): Response
    {
        $promotionId = (int) ($args['promotionId'] ?? 0);
        if ($promotionId <= 0) {
            return response(['success' => false, 'message' => 'Promotion ID is required'], 400);
        }

        try {
            $this->promotionService->recordClick($promotionId);
            return response(['success' => true], 200);
        } catch (\RuntimeException $e) {
            $status = $e->getCode();
            if (!is_int($status) || $status < 400 || $status > 599) {
                $status = 400;
            }
            return response(['success' => false, 'message' => $e->getMessage()], $status);
        }
    }

    public function addProductReview(Request $request, Response $response, array $args)
    {
        $id = isset($args['id_product']) ? (int) $args['id_product'] : null;
        if (!$id || $id <= 0) {
            return response([
                'success' => false,
                'message' => 'Product ID is required'
            ], 400);
        }

        $data = json_decode((string) $request->getBody(), true);
        if (!$data || !isset($data['review']) || !isset($data['rating']) || empty($data['order_id']) || $this->checkForExpolitCode($data['review'])) {
            return response([
                'success' => false,
                'message' => 'All data are required'
            ], 400);
        }

        $review = $data['review'];
        $rating = (int) $data['rating'];
        $orderId = $data['order_id'];

        // first check if the order exists and belongs to the customer
        $order = Order::where('reference', $orderId)->first();
        $product = Product::where('id_product', $id)->firstOrFail(); // Ensure the product exists

        if (!$order) {
            return response([
                'success' => false,
                'message' => 'Invalid order or customer'
            ], 400);
        }

        // save the review using the product service
        ProductReviews::create([
            'id_product' => $id,
            'id_customer' => $order ? $order->id_customer : null,
            'id_order' => $order ? $order->id_order : null,
            'id_manufacturer' => $product->manufacturer_id ?? null,
            'comment' => $review,
            'rating' => $rating
        ]);

        return response([
            'success' => true,
            'message' => 'Review added successfully'
        ]);
    }

    private function checkForExpolitCode(string $data): bool
    {
        // Check for common exploit patterns
        $patterns = [
            '/<script\b[^>]*>(.*?)<\/script>/is', // Script tags
            '/<\?php\b[^>]*>(.*?)<\/\?php>/is',   // PHP tags
            '/(union|select|insert|update|delete|drop|alter)\s+/i', // SQL keywords
            '/(eval|base64_decode|exec|shell_exec|system)\s*\(/i', // Dangerous functions
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $data)) {
                return true; // Exploit code found
            }
        }

        return false; // No exploit code found
    }

    public function getAllProductReviews(Request $request, Response $response)
    {
        $queryParams = $request->getQueryParams();
        $pagination = $this->getPaginationParams($queryParams);

        if ($queryParams['limit'] !== null) {
            $reviews = ProductReviews::query()
                ->limit((int) $queryParams['limit'])
                ->where('status', 'approved')
                ->get();
        } else {
            $reviews = ProductReviews::where('status', 'approved')->get();
        }

        //build all product from cache
        $reviewCompleteData = [];
        foreach ($reviews as $review) {
            try {
                $product = ProductEntity::create(['id' => $review->id_product], $this->productService);
                $reviewCompleteData[] = $this->mapReviewData($review, $product);
            } catch (\Exception $e) {
                Log::error("Skipping review ID {$review->id}, product resolution failed permanently: " . $e->getMessage());
                continue;
            }
        }

        return response([
            'success' => true,
            'data' => $reviewCompleteData,
        ]);
    }

    private function mapReviewData($review, ProductEntity $product): array
    {
        return [
            'id' => $review->id,
            'id_product' => $review->id_product,
            'product_name' => $product->name,
            'comment' => $review->comment,
            'rating' => $review->rating,
            'created_at' => $review->created_at,
            'id_manufacturer' => $review->id_manufacturer,
            'status' => $review->status,
        ];
    }

    /**
     * Summary of uploadCustomizationFile
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function uploadCustomizationFile(Request $request, Response $response)
    {
        $parsedBody = $request->getParsedBody();
        $idProduct = $parsedBody['id_product'] ?? null;

        $uploadedFiles = $request->getUploadedFiles();
        if (empty($uploadedFiles['file'])) {
            return response([
                'success' => false,
                'message' => 'No file uploaded',
            ], 400);
        }

        $file = $uploadedFiles['file'];

        // 1. Controllo errori di upload (es. limiti del php.ini superati)
        if ($file->getError() !== UPLOAD_ERR_OK) {
            return response([
                'success' => false,
                'message' => 'File upload error code: ' . $file->getError(),
            ], 400);
        }

        // 2. Recupero sicuro del percorso temporaneo (Standard PSR-7)
        $filePath = $file->getStream()->getMetadata('uri');
        if (empty($filePath)) {
            return response([
                'success' => false,
                'message' => 'Could not resolve temporary file path',
            ], 500);
        }

        // 3. Validazione di sicurezza reale: verifica che sia un'immagine e non uno script camuffato
        $imageInfo = @getimagesize($filePath);
        if ($imageInfo === false) {
            return response([
                'success' => false,
                'message' => 'Invalid image file',
            ], 400);
        }

        // 4. Controllo del MIME type reale
        $allowedMimeTypes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
        ];

        $mimeType = $imageInfo['mime'];
        if (!array_key_exists($mimeType, $allowedMimeTypes)) {
            return response([
                'success' => false,
                'message' => 'Invalid file type. Only JPEG, PNG, and GIF are allowed.',
            ], 400);
        }

        // 5. Generazione di un nome file sicuro e univoco basato sull'estensione del MIME type
        $extension = $allowedMimeTypes[$mimeType];
        $safeFilename = \Illuminate\Support\Str::uuid() . '.' . $extension;

        $s3Path = "customization/{$idProduct}/{$safeFilename}";

        // 6. Upload su S3
        S3Service::uploadFile($s3Path, $filePath);
        return response([
            'success' => true,
            'path' => $s3Path,
        ]);
    }

    /**
     * Create an image product starting from the configurator input
     */
    public function buildConfigurator(Request $request, Response $response, array $args)
    {
        $parsedBody = $request->getParsedBody();
        $idProduct = $args['id_product'] ?? null;
        $product = ProductEntity::createFromId((int) $idProduct, $this->productService);
        $bodyParamsAllowed = [
            'colors',
        ];
        $bodyParams = array_intersect_key($parsedBody, array_flip($bodyParamsAllowed));
        $prompt = "Change a colors of these product with " . implode(', ', $bodyParams['colors'] ?? []);
        $fileName = md5($idProduct.json_encode($bodyParams)).'.png';

        //check if file already exists
        $path = storage_path('/generated-images/' . $fileName);
        if (file_exists($path)) {
            return response([
                'success' => true,
                'message' => 'Configurator built for product ID ' . $idProduct,
                'image_generated' => $fileName,
            ]);
        }

        try {
             $sourceImage = build_product_image_url($product->getImageUrl(), $product->name);
             $imageGenerated = $this->openAIService->editImage($prompt, $sourceImage, $fileName);
        } catch (\Exception $e) {
            Log::error('Failed to generate image: ' . $e->getMessage());
            return response([
                'success' => false,
                'message' => 'Failed to generate image: ' . $e->getMessage(),
            ], 500);
        }


        // Implement the logic to build the configurator image for the product
        // This is a placeholder response
        return response([
            'success' => true,
            'message' => 'Configurator built for product ID ' . $idProduct,
            'image_generated' => $imageGenerated,
        ]);
    }
}
