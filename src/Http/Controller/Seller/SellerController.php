<?php
declare(strict_types=1);

namespace PS\Webservice\Http\Controller\Seller;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use PS\Webservice\Domain\Entities\ManufactureEntity;
use PS\Webservice\Domain\Entities\ProductEntity;
use PS\Webservice\Domain\Models\PS\Manufacturers\Manufacturer;
use PS\Webservice\Domain\Models\PS\Manufacturers\ManufacturerDetail;
use PS\Webservice\Facades\AwsCognitoClient;
use PS\Webservice\Facades\S3Service;
use PS\Webservice\Repositories\ManufacturerRepository;
use PS\Webservice\Repositories\RepositoryInterface;
use PS\Webservice\Service\Auth\AuthService;
use PS\Webservice\Service\AuthServiceInterface;
use PS\Webservice\Service\MailjetService;
use PS\Webservice\Service\PS\Mailer;
use PS\Webservice\Service\PS\PrestashopService;
use PS\Webservice\Service\PS\Product;
use PS\Webservice\Service\Promotions\PromotionService;
use PS\Webservice\Traits\FileResource;
use PS\Webservice\Traits\PaginationTrait;
use PS\Webservice\Traits\UseCache;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Ramsey\Uuid\Uuid;

class SellerController
{
    use PaginationTrait, UseCache, FileResource;

    protected AuthServiceInterface $authService;
    protected Mailer $mailer;
    /**
     * @var ManufacturerRepository $prestashopRepository
     */
    protected RepositoryInterface $prestashopRepository;
    protected PrestashopService $prestashopService;
    protected Product $productService;
    protected PromotionService $promotionService;

    protected MailjetService $mailjetService;

    const PASSWORD_VALIDATION = '/^(?=.*[0-9])(?=.*[!@#$%^&*])(?=.*[A-Z])(?=.*[a-z]).{8,}$/';

    public function __construct(AuthService $authService, PrestashopService $prestashop, Mailer $mailer, RepositoryInterface $prestashopRepository, Product $productService, MailjetService $mailjetService, PromotionService $promotionService)
    {
        $this->authService = $authService;
        $this->mailer = $mailer;
        $this->prestashopRepository = $prestashopRepository;
        $this->prestashopService = $prestashop;
        $this->productService = $productService;
        $this->mailjetService = $mailjetService;
        $this->promotionService = $promotionService;
    }

    public function orders(Request $request): ResponseInterface
    {
        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            $sellerId = (int) $manufacturer->id_manufacturer;
            $db = $manufacturer->getConnection();
            $params = $request->getQueryParams();
            $page = max(1, (int) ($params['page'] ?? 1));
            $perPage = 20;
            $statusId = isset($params['status']) ? (int) $params['status'] : null;
            $base = $db->table('orders as o')
                ->join('order_detail as d', 'd.id_order', '=', 'o.id_order')
                ->join('product as p', 'p.id_product', '=', 'd.product_id')
                ->where('p.id_manufacturer', $sellerId);
            $states = $this->sellerOrderStatusCounts($db, $base);
            $statuses = [];
            foreach ($states as $state) {
                $id = (int) $state->id;
                if (!isset($statuses[$id])) $statuses[$id] = ['id' => $id, 'name' => $state->name ?: 'Stato ' . $id, 'count' => 0];
                $statuses[$id]['count'] += (int) $state->count;
            }
            if (($params['preparation'] ?? '') === '1') {
                $preparationIds = array_column(array_filter($statuses, static fn (array $state): bool => stripos($state['name'], 'preparazion') !== false), 'id');
                $base->whereIn('o.current_state', $preparationIds);
            } elseif ($statusId !== null) {
                $base->where('o.current_state', $statusId);
            }
            $total = (clone $base)->distinct()->count('o.id_order');
            $orders = (clone $base)->leftJoin('currency as currency', 'currency.id_currency', '=', 'o.id_currency')->leftJoin('order_state_lang as sl', function ($join): void {
                $join->on('sl.id_order_state', '=', 'o.current_state')->on('sl.id_lang', '=', 'o.id_lang');
            })->select('o.id_order', 'o.id_cart', 'o.id_lang', 'o.reference', 'o.date_add', 'o.current_state', 'sl.name as status', 'currency.iso_code as currency')
                ->distinct()->orderByDesc('o.id_order')->offset(($page - 1) * $perPage)->limit($perPage)->get();
            $trackingIds = $this->singleSellerOrderIds($db, $orders->pluck('id_order')->all(), $sellerId);
            $tracking = $this->prestashopService->getTrackingForOrders($trackingIds);
            $items = [];
            foreach ($orders as $order) {
                $lines = $db->table('order_detail as d')->join('product as p', 'p.id_product', '=', 'd.product_id')
                    ->where('d.id_order', $order->id_order)->where('p.id_manufacturer', $sellerId)
                    ->select('d.id_order_detail', 'd.product_id', 'd.product_name', 'd.product_quantity', 'd.product_attribute_id', 'd.id_customization', 'd.unit_price_tax_incl')->get();
                $images = [];
                $productIds = $lines->pluck('product_id')->unique()->values()->all();
                if ($productIds !== []) {
                    $imageRows = $db->table('image')->whereIn('id_product', $productIds)
                        ->orderByDesc('cover')->orderBy('position')->orderBy('id_image')
                        ->get(['id_product', 'id_image']);
                    foreach ($imageRows as $image) {
                        $images[(int) $image->id_product] ??= (int) $image->id_image;
                    }
                }
                $products = [];
                foreach ($lines as $line) {
                    $details = [];
                    if ((int) $line->product_attribute_id > 0) {
                        $variants = $db->table('product_attribute_combination as c')
                            ->join('attribute as a', 'a.id_attribute', '=', 'c.id_attribute')
                            ->join('attribute_lang as al', function ($join) use ($order): void {
                                $join->on('al.id_attribute', '=', 'a.id_attribute')->where('al.id_lang', '=', $order->id_lang);
                            })->join('attribute_group_lang as agl', function ($join) use ($order): void {
                                $join->on('agl.id_attribute_group', '=', 'a.id_attribute_group')->where('agl.id_lang', '=', $order->id_lang);
                            })->where('c.id_product_attribute', $line->product_attribute_id)
                            ->select('agl.name as label', 'al.name as value')->get();
                        foreach ($variants as $variant) $details[] = ['label' => (string) $variant->label, 'value' => (string) $variant->value];
                    }
                    if ((int) $line->id_customization > 0) {
                        $customizations = $db->table('customization as c')
                            ->join('customized_data as cd', 'cd.id_customization', '=', 'c.id_customization')
                            ->leftJoin('customization_field_lang as fl', function ($join) use ($order): void {
                                $join->on('fl.id_customization_field', '=', 'cd.index')->where('fl.id_lang', '=', $order->id_lang);
                            })->where('c.id_customization', $line->id_customization)->where('c.id_cart', $order->id_cart)
                            ->where('cd.type', 1)->select('fl.name as label', 'cd.value')->distinct()->get();
                        foreach ($customizations as $customization) {
                            if (trim((string) $customization->value) !== '') $details[] = ['label' => $customization->label ?: 'Personalizzazione', 'value' => (string) $customization->value];
                        }
                    }
                    $necklace = null;
                    if ((int) $line->id_customization > 0 && $db->getSchemaBuilder()->hasTable('webserviceapi_necklace_order')) {
                        $record = $db->table('webserviceapi_necklace_order')->where('id_order', $order->id_order)
                            ->where('id_customization', $line->id_customization)->where('id_product', $line->product_id)->first();
                        if ($record !== null) {
                            $metadata = json_decode($record->configuration_json, true);
                            if (is_array($metadata)) $necklace = \PS\Webservice\Service\Necklace\NecklacePresentation::decorate($metadata);
                        }
                    }
                    $products[] = ['id' => (int) $line->id_order_detail, 'name' => (string) $line->product_name, 'image' => isset($images[(int) $line->product_id]) ? build_product_image_url($images[(int) $line->product_id], (string) $line->product_name, 'small_default') : null, 'quantity' => (int) $line->product_quantity, 'unit_price_tax_incl' => $line->unit_price_tax_incl === null ? null : (float) $line->unit_price_tax_incl, 'details' => $details, 'necklace' => $necklace];
                }
                $items[] = ['id' => (int) $order->id_order, 'reference' => (string) $order->reference, 'date' => (string) $order->date_add, 'status_id' => (int) $order->current_state, 'status' => $order->status ?: 'Stato ' . $order->current_state, 'currency' => $order->currency, 'tracking' => $tracking[$order->id_order] ?? null, 'items' => $products];
            }
            return response(['items' => $items, 'statuses' => array_values($statuses), 'total' => $total, 'page' => $page, 'per_page' => $perPage]);
        } catch (\Throwable $e) {
            Log::error('Unable to load seller orders', ['exception' => $e::class]);
            return response(['message' => 'Unable to load seller orders'], 500);
        }
    }

    /** A single order-level tracking number cannot be attributed to multiple sellers. */
    private function singleSellerOrderIds(\Illuminate\Database\ConnectionInterface $db, array $orderIds, int $sellerId): array
    {
        if ($orderIds === []) return [];
        $manufacturer = $db->getQueryGrammar()->wrap('p.id_manufacturer');
        return $db->table('order_detail as d')->leftJoin('product as p', 'p.id_product', '=', 'd.product_id')
            ->whereIn('d.id_order', $orderIds)->groupBy('d.id_order')
            ->havingRaw('COUNT(*) = COUNT(' . $manufacturer . ') AND COUNT(DISTINCT ' . $manufacturer . ') = 1 AND MIN(' . $manufacturer . ') = ?', [$sellerId])
            ->pluck('d.id_order')->map(static fn ($id): int => (int) $id)->all();
    }

    /** Count each seller order once per state, including with a PrestaShop table prefix. */
    private function sellerOrderStatusCounts(\Illuminate\Database\ConnectionInterface $db, \Illuminate\Database\Query\Builder $base): \Illuminate\Support\Collection
    {
        $orderId = $db->getQueryGrammar()->wrap('o.id_order');
        return (clone $base)->leftJoin('order_state_lang as sl', function ($join): void {
            $join->on('sl.id_order_state', '=', 'o.current_state')->on('sl.id_lang', '=', 'o.id_lang');
        })->select('o.current_state as id', 'sl.name')
            ->selectRaw('COUNT(DISTINCT ' . $orderId . ') as count')
            ->groupBy('o.current_state', 'sl.name')->get();
    }

    public function healthCheck(Request $request): ResponseInterface
    {
        //check connection to DB
        try {
            $this->prestashopRepository->checkConnection();
        } catch (\Throwable $e) {
            Log::error('Database connection failed: ' . $e->getMessage());
            return response(['status' => 'error', 'message' => 'Database connection failed'], 500);
        }
        
        return response(['status' => 'ok'], 200);
    }

    public function register(Request $request): ResponseInterface
    {
        $bodyParams = $this->requireArrayPayload($request->getParsedBody());
        $avatarUpload = $request->getUploadedFiles()['avatar'] ?? null;
        $authorizationHeader = $request->getHeaderLine('Authorization');

        if ($authorizationHeader !== '') {
            try {
                $authToken = $this->authService->check($request);
                $identity = $this->extractAuthenticatedIdentity($authToken);

                if (empty($identity['email']) || (!empty($bodyParams['email']) && strcasecmp(trim((string) $bodyParams['email']), $identity['email']) !== 0)) {
                    throw new \RuntimeException('Authenticated email mismatch');
                }
                $bodyParams['email'] = $identity['email'];
                $bodyParams['first_name'] = $bodyParams['first_name'] ?? ($identity['first_name'] ?? null);
                $bodyParams['last_name'] = $bodyParams['last_name'] ?? ($identity['last_name'] ?? null);
                $bodyParams['auth_token'] = $authToken;
            } catch (\Throwable $e) {
                //FIXME IT'S A BUG
                Log::error('Unable to resolve authenticated user during seller conversion: ' . $e->getMessage());
                return response(['error' => 'Invalid authenticated user'], 401);
            }
        }

        if (!empty($bodyParams['shop_name'])) {
            $name = trim((string) $bodyParams['shop_name']);
        } else {
            $name = trim(((string) ($bodyParams['first_name'] ?? '')) . ' ' . ((string) ($bodyParams['last_name'] ?? '')));
        }

        $this->normalizeLegacySellerAddress($bodyParams);
        $bodyParams['name'] = $name;

        try {
            Validator::validate($bodyParams, [
                'first_name' => 'max:255',
                'last_name' => 'max:255',
                'email' => 'email|max:64',
                'shop_name' => 'required|max:255',
                'address' => 'required|max:255',
                'city' => 'required|max:255',
            ]);

            $collection = collect([
                'name' => $bodyParams["name"],
                'email' => $bodyParams['email'] ?? null,
                'password' => $bodyParams['password'] ?? null,
                'is_seller' => true,
                'first_name' => $bodyParams['first_name'] ?? null,
                'last_name' => $bodyParams['last_name'] ?? null,
                'fiscal_code' => $bodyParams['fiscal_code'] ?? null,
                'vat_number' => $bodyParams['vat_number'] ?? null,
                'address' => $bodyParams['address'] ?? null,
                'city' => $bodyParams['city'] ?? null,
                'state' => $bodyParams['state'] ?? null,
                'country' => $bodyParams['country'] ?? null,
                'id_country' => $bodyParams['id_country'] ?? null,
                'id_state' => $bodyParams['id_state'] ?? null,
                'id_lang' => $bodyParams['id_lang'] ?? null,
                'zip_code' => $bodyParams['zip_code'] ?? null,
                'phone_number' => $bodyParams['phone_number'] ?? null,
                'auth_token' => $bodyParams['auth_token'] ?? null,
                'avatar' => $bodyParams['avatar'] ?? null,
                'premium' => $bodyParams['premium'] ?? 0,
            ]);

            $data = $collection->only(
                'name',
                'email',
                'password',
                'is_seller',
                'first_name',
                'last_name',
                'fiscal_code',
                'vat_number',
                'address',
                'city',
                'state',
                'country',
                'id_country',
                'id_state',
                'id_lang',
                'zip_code',
                'phone_number',
                'auth_token',
                'premium',
            );

            if (Manufacturer::query()->where('email', $data->get('email'))->exists()) {
                return response(['error' => 'Validation error: email already exists'], 400);
            }

        } catch (\Throwable $e) {
            Log::error("Validation error: " . $e->getMessage());
            return response(['error' => 'Validation error: ' . $e->getMessage()], 400);
        }

        $signup = $this->authService->signUp(
            ManufactureEntity::create($data->toArray(), $this->prestashopService)
        );
        if ($signup === false) {
            Log::error("Sign up failed");
            return response(['error' => 'Sign up failed'], 400);
        }

        $sub = $signup['sub'] ?? null;
        if ($sub === null) {
            Log::error('Missing Cognito sub after sign up');
            if (($signup['is_new_user'] ?? false) === true) {
                $this->deleteNewCognitoUser($signup, $bodyParams['email'] ?? null);
            }
            return response(['error' => 'Sign up failed'], 500);
        }

        $uuid = Uuid::uuid4()->toString();

        // save user in prestashop database
        try {
            //upload avatar
            if ($avatarUpload instanceof UploadedFileInterface && $avatarUpload->getError() === UPLOAD_ERR_OK) {
                $clientFilename = (string) $avatarUpload->getClientFilename();
                $extension = strtolower(pathinfo($clientFilename, PATHINFO_EXTENSION));
                $allowedExtensions = ['jpeg', 'jpg', 'png', 'gif'];

                if ($extension !== '' && !in_array($extension, $allowedExtensions, true)) {
                    throw new \InvalidArgumentException('Invalid avatar file type', 400);
                }

                $size = $avatarUpload->getSize();
                if ($size !== null && $size > 2 * 1024 * 1024) {
                    throw new \InvalidArgumentException('Avatar file too large', 400);
                }

                $avatarFileName = $this->buildAvatarFileName($clientFilename, $extension, $uuid);
                Log::debug("Uploading avatar for user {$bodyParams['email']} to S3 with key {$avatarFileName}");
                $avatar = S3Service::uploadAvatarToS3($avatarUpload, $avatarFileName);
            } else {
                $avatar = null;
            }
            $entity = ManufactureEntity::create(
                [
                    'name' => $name,
                    'email' => $data['email'],
                    'sub' => $sub,
                    'link_rewrite' => slugify($name),
                    'uuid' => $uuid,
                    'avatar' => $avatar,
                    'first_name' => $data['first_name'] ?? null,
                    'last_name' => $data['last_name'] ?? null,
                    'fiscal_code' => $data['fiscal_code'] ?? null,
                    'vat_number' => $data['vat_number'] ?? null,
                    'address' => $data['address'] ?? null,
                    'city' => $data['city'] ?? null,
                    'state' => $data['state'] ?? null,
                    'country' => $data['country'] ?? null,
                    'id_country' => $data['id_country'] ?? null,
                    'id_state' => $data['id_state'] ?? null,
                    'id_lang' => $data['id_lang'] ?? null,
                    'zip_code' => $data['zip_code'] ?? null,
                    'phone_number' => $data['phone_number'] ?? null,
                    'premium' => (bool) $data['premium'] ?? false,
                    'iban' => $data['iban'] ?? null,
                    'shop_name' => $data['shop_name'] ?? null,
                    'alias' => 'default',
                ],
                $this->prestashopService
            );
            $this->prestashopRepository->signupNewManufacturer(
                $entity
            );

            $manufacturer = Manufacturer::query()->where('uuid', $uuid)->first();
            if ($manufacturer !== null) {
                $this->upsertManufacturerDetails((int) $manufacturer->id_manufacturer, $entity->toArray());
            }
        } catch (\Throwable $e) {
            Log::error("Failed to save user: " . $e->getMessage());
            if (($signup['is_new_user'] ?? false) === true) {
                $this->deleteNewCognitoUser($signup, $bodyParams['email'] ?? null);
            }
            return response(['error' => 'Failed to save seller profile'], 500);
        }

        try {
            $this->mailer->sendSignupSellerMail($bodyParams['email'], $name);
            if(($bodyParams['premium'] ?? 0) == 1){
                $this->mailer->sendPremiumSignUpMail($bodyParams['email'], $name);
            }

        } catch (\Throwable $e) {
            Log::critical("Failed to send sign up email: " . $e->getMessage());
        }

        try {
            $contactId = $this->mailjetService->createNewContact($entity->email, $entity->first_name ?? '', $entity->last_name ?? '');
            $this->mailjetService->setContactListSubscription($contactId, env('MAILJET_ARTIGIANI_LIST_ID', 10663906));
        } catch (\Exception $e) {
            Log::critical('Stripe SellerController: failed to create new contact in Mailjet for email ' . $entity->email . ': ' . $e->getMessage());
        }

        return response(
            [
                'seller' => $manufacturer !== null ? $this->serializeManufacturer($manufacturer->fresh('details')) : null,
            ]
            ,
            201
        );
    }

    public function sellerProucts(Request $request, mixed $response = null, array $args = []): ResponseInterface
    {
        try {
            $sellerId = $this->resolveManufacturerIdBySellerIdentifier($args['sellerid'] ?? null);
            if ($sellerId === null) {
                return response(['success' => false, 'message' => 'Seller ID is required'], 400);
            }

            $productList = $this->prestashopRepository->getProductAddToCart($sellerId);
            $products = [];
            foreach ($productList as $row) {
                $product = ProductEntity::create(['id' => $row->id_product], $this->productService); //FIXME: passare il service corretto se necessario
                $idDefaultImage = $product->getImages()[0]['id'] ?? 0;
                try {
                    $products[] = [
                        'id_product' => (int) $row->id_product,
                        'product_name' => $product->name,
                        'reference' => $row->reference,
                        'number_of_carts' => (int) $row->total_quantity_added_to_cart,
                        'number_of_orders' => (int) $row->total_orders,
                        'price' => (float) $product->original_price,
                        'image' => build_product_image_url($idDefaultImage, $row->product_name, 'small_default'),
                        'url' => $product->url
                    ];
                } catch (\Exception $e) {
                    Log::error('Errore durante la creazione dell\'oggetto ProductEntity per il prodotto con ID ' . $row->id_product . ': ' . $e->getMessage(), [
                        'trace' => $e->getTraceAsString()
                    ]);
                    continue; // Salta questo prodotto e continua con il prossimo
                }
            }

            return response(['success' => true, 'data' => $products], 200);

        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function confirmToken(Request $request): ResponseInterface
    {
        $payload = $this->requireArrayPayload($request->getParsedBody());
        $token = $payload['token'] ?? null;
        if (empty($token)) {
            return response(["error" => "Invalid token"], 400);
        }

        if ($this->authService->confirmToken((string) $token)) {
            return response(['message' => 'Token confirmed successfully'], 200);
        }

        return response(['error' => 'Invalid or expired token'], 400);
    }

    public function login(Request $request): ResponseInterface
    {
        $payload = $this->requireArrayPayload($request->getParsedBody());

        try {
            Validator::validate($payload, [
                'email' => 'required|email|max:255',
                'password' => 'required|string|min:8|max:64',
            ]);
        } catch (\Throwable $e) {
            return response(['error' => 'Validation error: ' . $e->getMessage()], 400);
        }

        try {
            $userAuth = $this->authService->authenticate($request);
            if (!is_array($userAuth) || !empty($userAuth['error'])) {
                return response(['success' => false, 'message' => 'User not authenticated'], 401);
            }

            $isSeller = (bool) $this->extractCognitoAttribute((string) ($userAuth['id_token'] ?? ''), 'custom:seller');
            if ($isSeller !== true) {
                return response(['success' => false, 'message' => 'Seller not found'], 404);
            }

            $decodedToken = AwsCognitoClient::decodeAccessToken((string) $userAuth['access_token']);
            $sub = $decodedToken['sub'] ?? null;
            if ($sub === null) {
                return response(['success' => false, 'message' => 'User not authenticated'], 401);
            }

            $manufacturer = Manufacturer::query()->with('details')->where('email', $payload['email'])->first();
            if ($manufacturer === null) {
                return response(['success' => false, 'message' => 'Seller not found'], 404);
            }

            if ($manufacturer->sub !== $sub) {
                $manufacturer->sub = $sub;
                $manufacturer->save();
            }

            return response([
                'success' => true,
                'message' => 'Seller authenticated',
                'refresh_token' => $userAuth['refresh_token'] ?? null,
                'id_token' => $userAuth['id_token'] ?? null,
                'access_token' => $userAuth['access_token'] ?? null,
                'seller' => $this->serializeManufacturer($manufacturer->fresh('details')),
            ]);
        } catch (\Throwable $e) {
            Log::error('Seller login failed: ' . $e->getMessage());
            return response(['success' => false, 'message' => 'User not authenticated'], 401);
        }
    }

    public function refresh(Request $request): ResponseInterface
    {
        try {
            $token = $this->authService->check($request);
            $decodedToken = AwsCognitoClient::decodeAccessToken($token);
            $idToken = Cache::get(($decodedToken['sub'] ?? '') . 'id_token');

            return response([
                'success' => true,
                'token' => $token,
                'id_token' => $idToken,
            ]);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 401);
        }
    }

    public function me(Request $request): ResponseInterface
    {
        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            return response([
                'success' => true,
                'data' => $this->serializeManufacturer($manufacturer),
            ]);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 401);
        }
    }

    public function updateMe(Request $request): ResponseInterface
    {
        $payload = $this->requireArrayPayload($request->getParsedBody());

        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);

            if (isset($payload['shop_name']) && is_string($payload['shop_name']) && trim($payload['shop_name']) !== '') {
                $manufacturer->name = trim($payload['shop_name']);
                $manufacturer->link_rewrite = slugify($manufacturer->name);
            }

            if (isset($payload['email']) && is_string($payload['email']) && trim($payload['email']) !== '') {
                $manufacturer->email = trim($payload['email']);
            }

            $manufacturer->save();
            $this->upsertManufacturerDetails((int) $manufacturer->id_manufacturer, $payload);

            return response([
                'success' => true,
                'data' => $this->serializeManufacturer($manufacturer->fresh('details')),
            ]);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function dashboardSummary(Request $request): ResponseInterface
    {
        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            $filter = ['filter[id_manufacturer]' => '[' . (int) $manufacturer->id_manufacturer . ']'];

            $totalProducts = $this->productService->countProducts($filter + ['filter[active]' => 1]);
            $totalRevenue = $this->prestashopRepository->getTotalRevenue((int) $manufacturer->id_manufacturer);
            $totalAddToCart = $this->prestashopRepository->getTotalAddToCart((int) $manufacturer->id_manufacturer);
            $totalOrders = $this->prestashopRepository->getTotalNumberOfOrders((int) $manufacturer->id_manufacturer);
            // $reviews = $this->prestashopRepository->getManufacturertReviews((int) $manufacturer->id_manufacturer);

            // retrive commission value from manufacturer_detail table
            $commission = (float) $manufacturer->details->commission;
            $totalRevenue = $totalRevenue * (1 - $commission / 100);

            return response([
                'currency' => 'eur',
                'total_revenue' => $totalRevenue,
                'total_orders' => $totalOrders,
                'total_add_to_cart' => $totalAddToCart,
                'active_products' => $totalProducts,
            ]);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function dashboardProductsMetrics(Request $request): ResponseInterface
    {
        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            $pagination = $this->getPaginationParams($request->getQueryParams());
            $products = $this->productService->getProductByManufacture(
                (string) $manufacturer->id_manufacturer,
                null,
                ['limit' => min($pagination['per_page'], 50), 'page' => $pagination['page']]
            );

            $metrics = [
                'total' => $this->productService->countProducts(['filter[id_manufacturer]' => '[' . (int) $manufacturer->id_manufacturer . ']']),
                'active' => 0,
                'inactive' => 0,
                'on_sale' => 0,
            ];

            foreach ($products as $product) {
                $data = $product->toArray();
                if ((int) ($data['active'] ?? 0) === 1) {
                    $metrics['active']++;
                } else {
                    $metrics['inactive']++;
                }

                if (!empty($data['on_sale'])) {
                    $metrics['on_sale']++;
                }
            }

            return response(['success' => true, 'data' => $metrics]);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function products(Request $request): ResponseInterface
    {
        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            $queryParams = $request->getQueryParams();
            $payload = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
            $categoryId = $payload['category'] ?? $queryParams['category'] ?? null;
            $sort = $payload['sort_by'] ?? $queryParams['sort_by'] ?? 'id_DESC';
            $pagination = $this->getPaginationParams($queryParams + $payload);

            $products = $this->productService->getProductByManufacture(
                (string) $manufacturer->id_manufacturer,
                is_string($categoryId) ? $categoryId : null,
                ['limit' => $pagination['per_page'], 'page' => $pagination['page']],
                $sort
            );

            $totalProducts = $this->productService->countProducts([
                'filter[id_manufacturer]' => '[' . (int) $manufacturer->id_manufacturer . ']'
            ]);

            return response($this->paginatedResponse(
                $products->toArray(),
                $pagination['page'],
                $pagination['per_page'],
                $totalProducts
            ));
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function promotionPackages(Request $request): ResponseInterface
    {
        try {
            $position = $request->getQueryParams()['position'] ?? null;
            $position = is_string($position) ? trim($position) : null;

            $packages = $this->promotionService->getAvailablePackages($position);
            return response(['success' => true, 'data' => $packages->toArray()]);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function promotableProducts(Request $request): ResponseInterface
    {
        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            $pagination = $this->getPaginationParams($request->getQueryParams());
            $products = $this->productService->getProductByManufacture(
                (string) $manufacturer->id_manufacturer,
                null,
                ['limit' => $pagination['per_page'], 'page' => $pagination['page']],
                'id_DESC'
            );

            $promotable = [];
            foreach ($products as $product) {
                $productData = $product->toArray();
                $productId = (int) ($productData['id'] ?? 0);
                if ($productId <= 0) {
                    continue;
                }

                if (!$this->promotionService->isProductPromotable((int) $manufacturer->id_manufacturer, $productId)) {
                    continue;
                }

                $promotable[] = $productData;
            }

            return response(['success' => true, 'data' => $promotable]);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function createPromotion(Request $request): ResponseInterface
    {
        try {
            $payload = $this->requireArrayPayload($request->getParsedBody());
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            $productId = isset($payload['product_id']) ? (int) $payload['product_id'] : 0;
            $packageId = isset($payload['package_id']) ? (int) $payload['package_id'] : 0;

            if ($productId <= 0 || $packageId <= 0) {
                return response(['success' => false, 'message' => 'product_id and package_id are required'], 400);
            }

            $promotion = $this->promotionService->createPromotionRequest((int) $manufacturer->id_manufacturer, $productId, $packageId);
            return response(['success' => true, 'data' => $promotion->toArray()], 201);
        } catch (\RuntimeException $e) {
            $status = $e->getCode();
            if (!is_int($status) || $status < 400 || $status > 599) {
                $status = 400;
            }
            return response(['success' => false, 'message' => $e->getMessage()], $status);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function createPromotionCheckoutSession(Request $request, mixed $response = null, array $args = []): ResponseInterface
    {
        $payload = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];

        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            $promotionId = (int) ($args['promotionId'] ?? 0);
            if ($promotionId <= 0) {
                return response(['success' => false, 'message' => 'Promotion ID is required'], 400);
            }

            $session = $this->promotionService->createCheckoutSession(
                (int) $manufacturer->id_manufacturer,
                $promotionId,
                isset($payload['success_url']) ? (string) $payload['success_url'] : null,
                isset($payload['cancel_url']) ? (string) $payload['cancel_url'] : null
            );

            return response([
                'success' => true,
                'data' => [
                    'promotion_id' => $promotionId,
                    'stripe_session_id' => (string) $session->id,
                    'payment_url' => (string) $session->url,
                ],
            ], 201);
        } catch (\RuntimeException $e) {
            $status = $e->getCode();
            if (!is_int($status) || $status < 400 || $status > 599) {
                $status = 400;
            }
            return response(['success' => false, 'message' => $e->getMessage()], $status);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function productDetail(Request $request, mixed $response = null, array $args = []): ResponseInterface
    {
        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            $productId = (int) ($args['id_product'] ?? 0);
            if ($productId <= 0) {
                return response(['success' => false, 'message' => 'Product ID is required'], 400);
            }

            $product = $this->productService->getProductById($productId);
            if ($product === null) {
                return response(['success' => false, 'message' => 'Product not found'], 404);
            }

            $data = $product->withFeatures()->toArray();
            if ((int) ($data['id_manufacturer'] ?? 0) !== (int) $manufacturer->id_manufacturer) {
                return response(['success' => false, 'message' => 'Forbidden'], 403);
            }

            return response(['success' => true, 'data' => $data]);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function updateProduct(Request $request, mixed $response = null, array $args = []): ResponseInterface
    {
        $payload = $this->requireArrayPayload($request->getParsedBody());

        try {
            $manufacturer = $this->resolveAuthenticatedManufacturer($request);
            $productId = (int) ($args['id_product'] ?? 0);
            if ($productId <= 0) {
                return response(['success' => false, 'message' => 'Product ID is required'], 400);
            }

            $product = $this->productService->getProductById($productId);
            if ($product === null) {
                return response(['success' => false, 'message' => 'Product not found'], 404);
            }

            $productData = $product->toArray();
            if ((int) ($productData['id_manufacturer'] ?? 0) !== (int) $manufacturer->id_manufacturer) {
                return response(['success' => false, 'message' => 'Forbidden'], 403);
            }

            $allowedFields = ['name', 'description', 'description_short', 'meta_title', 'meta_description', 'active'];
            $updateData = array_intersect_key($payload, array_flip($allowedFields));
            if ($updateData === []) {
                return response(['success' => false, 'message' => 'No updatable fields provided'], 400);
            }

            //FIXME: quando eseguiamo il update dobbiamo fare il trigger della ai per creare la descrizione
            $this->productService->updateProduct($productId, $updateData);

            return response(['success' => true, 'message' => 'Product updated']);
        } catch (\Throwable $e) {
            return response(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    public function deleteProduct(Request $request, mixed $response = null, array $args = []): ResponseInterface
    {
        return response(['success' => false, 'message' => 'Seller product deletion is not implemented yet'], 501);
    }

    public function updateProductDiscount(Request $request, mixed $response = null, array $args = []): ResponseInterface
    {
        return response(['success' => false, 'message' => 'Seller product discount update is not implemented yet'], 501);
    }

    public function deleteProductDiscount(Request $request, mixed $response = null, array $args = []): ResponseInterface
    {
        return response(['success' => false, 'message' => 'Seller product discount deletion is not implemented yet'], 501);
    }

    /**
     * @param mixed $payload
     * @return array<string, mixed>
     */
    private function requireArrayPayload(mixed $payload): array
    {
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Invalid payload format', 400);
        }

        return $payload;
    }

    /** @param array<string, mixed> $bodyParams */
    private function normalizeLegacySellerAddress(array &$bodyParams): void
    {
        if (!empty($bodyParams['city']) || !is_string($bodyParams['address'])) {
            return;
        }

        $parts = [];
        $pattern = '/^\s*(.+?)\s*,\s*(\d+)\s*,\s*(\d{5})\s*,\s*([^,]+)\s*,\s*([^,]+)\s*,\s*(.+?)\s*$/';
        if (preg_match($pattern, $bodyParams['address'], $parts) !== 1) {
            return;
        }

        $bodyParams['address'] = trim($parts[1]) . ', ' . trim($parts[2]);
        $bodyParams['zip_code'] ??= trim($parts[3]);
        $bodyParams['city'] = trim($parts[4]);
        $bodyParams['state'] ??= trim($parts[5]);
        $bodyParams['country'] ??= trim($parts[6]);
    }

    private function deleteNewCognitoUser(array $signup, ?string $email): void
    {
        $username = (string) ($signup['sub'] ?? $email ?? '');
        if ($username === '') {
            Log::warning('Unable to rollback Cognito seller: missing username');
            return;
        }

        try {
            AwsCognitoClient::deleteUserAsAdmin($username);
        } catch (\Throwable $cleanupException) {
            Log::error('Unable to rollback Cognito seller: ' . $cleanupException->getMessage());
        }
    }

    private function resolveAuthenticatedManufacturer(Request $request): Manufacturer
    {
        $accessToken = $this->authService->check($request);
        $decodedToken = AwsCognitoClient::decodeAccessToken($accessToken);
        $sub = $decodedToken['sub'] ?? null;

        if (!is_string($sub) || $sub === '') {
            throw new \RuntimeException('Invalid access token', 401);
        }

        $manufacturer = Manufacturer::query()->with('details')->with('address')->where('sub', $sub)->first();
        if ($manufacturer !== null) {
            return $manufacturer;
        }

        throw new \RuntimeException('Seller not found', 404);
    }

    private function upsertManufacturerDetails(int $manufacturerId, array $payload): void
    {
        $detailFields = [
            'first_name',
            'last_name',
            'fiscal_code',
            'vat_number',
            'address',
            'city',
            'state',
            'country',
            'zip_code',
            'phone_number',
            'avatar',
        ];

        $details = [];
        foreach ($detailFields as $field) {
            if (array_key_exists($field, $payload)) {
                $details[$field] = $payload[$field];
            }
        }

        if ($details === []) {
            return;
        }

        ManufacturerDetail::query()->updateOrCreate(
            ['id_manufacturer' => $manufacturerId],
            $details
        );
    }

    private function extractCognitoAttribute(string $accessToken, string $attributeName): ?string
    {
        $attributes = AwsCognitoClient::decodeAccessToken($accessToken);
        if (isset($attributes[$attributeName])) {
            return $attributes[$attributeName];
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function extractAuthenticatedIdentity(string $accessToken): array
    {
        $decodedAccessToken = AwsCognitoClient::decodeAccessToken($accessToken);
        $sub = $decodedAccessToken['sub'] ?? null;
        if (!is_string($sub) || $sub === '') {
            throw new \RuntimeException('Invalid access token', 401);
        }

        $idToken = $this->getFromCache($sub);
        if (!is_string($idToken) || $idToken === '') {
            throw new \RuntimeException('Missing id token for authenticated user', 401);
        }

        $decodedIdToken = AwsCognitoClient::decodeAccessToken($idToken);
        if (($decodedAccessToken['token_use'] ?? null) !== 'access'
            || (int) ($decodedAccessToken['exp'] ?? 0) <= time()
            || ($decodedIdToken['token_use'] ?? null) !== 'id'
            || ($decodedIdToken['sub'] ?? null) !== $sub
            || (int) ($decodedIdToken['exp'] ?? 0) <= time()
            || !in_array($decodedIdToken['email_verified'] ?? false, [true, 'true', 1, '1'], true)) {
            throw new \RuntimeException('Invalid authenticated identity', 401);
        }
        $firstName = trim((string) ($decodedIdToken['given_name'] ?? ''));
        $lastName = trim((string) ($decodedIdToken['family_name'] ?? ''));
        $name = trim((string) ($decodedIdToken['name'] ?? ''));

        if (($firstName === '' || $lastName === '') && $name !== '') {
            $nameParts = preg_split('/\s+/', $name, 2) ?: [];
            $firstName = $firstName !== '' ? $firstName : (string) ($nameParts[0] ?? '');
            $lastName = $lastName !== '' ? $lastName : (string) ($nameParts[1] ?? '');
        }

        return [
            'email' => (string) ($decodedIdToken['email'] ?? $decodedAccessToken['username'] ?? ''),
            'first_name' => $firstName,
            'last_name' => $lastName,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeManufacturer(Manufacturer $manufacturer): array
    {
        $data = $manufacturer->toArray();
        $data['shop_name'] = $data['name'] ?? null;
        $data['seller_id'] = $data['sub'] ?? null;
        $data['avatar'] = ManufacturerDetail::getAvatar($data['id_manufacturer']);
        return $data;
    }

    private function resolveManufacturerIdBySellerIdentifier(mixed $sellerIdentifier): ?int
    {
        if (!is_string($sellerIdentifier) && !is_int($sellerIdentifier)) {
            return null;
        }

        $value = trim((string) $sellerIdentifier);
        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            $sellerId = (int) $value;
            return $sellerId > 0 ? $sellerId : null;
        }

        $manufacturer = Manufacturer::query()
            ->select('id_manufacturer')
            ->where('sub', $value)
            ->first();

        if ($manufacturer === null) {
            return null;
        }

        $sellerId = (int) ($manufacturer->id_manufacturer ?? 0);
        return $sellerId > 0 ? $sellerId : null;
    }


    private function buildAvatarFileName(string $clientFilename, string $extension, string $uuid): string
    {
        $baseName = pathinfo($clientFilename, PATHINFO_FILENAME);
        $slugBaseName = slugify((string) $baseName);
        $safeBaseName = $slugBaseName !== 'n-a' ? $slugBaseName : 'avatar';

        if ($extension === '') {
            return $safeBaseName . '-' . $uuid;
        }

        return $safeBaseName . '-' . $uuid . '.' . $extension;
    }
}
