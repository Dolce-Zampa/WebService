<?php
declare(strict_types=1);

namespace PS\Webservice\Http\Controller;

use PS\Webservice\Domain\Entities\CartEntity;
use PS\Webservice\Domain\Entities\CartRuleEntity;
use PS\Webservice\Domain\Object\Filter;
use PS\Webservice\Facades\JsonDataStorage;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use PS\Webservice\Service\PS\Cart;
use PS\Webservice\Service\PS\PrestashopConnectorException;
use PS\Webservice\Repositories\PrestashopRepository;
use PS\Webservice\Service\Necklace\NecklacePreviewAccess;
use PS\Webservice\Service\PS\CartUpdateNotFoundException;
use PS\Webservice\Service\PurchaseProtection\CartPaymentGuard;
use PS\Webservice\Service\PurchaseProtection\CheckoutCartLock;

class CartController extends Controller {
    protected Cart $cartService;

    public function __construct(
        Cart $cartService,
        private readonly ?CartPaymentGuard $cartPaymentGuard = null,
        private readonly ?PrestashopRepository $cartCustomers = null,
        private readonly ?NecklacePreviewAccess $guestCartAccess = null,
    )
    {
        $this->cartService = $cartService;
    }

    private function cartCustomerId(Request $request): ?int
    {
        $sub = $request->getAttribute('user_id');
        return is_string($sub) && $sub !== '' ? $this->cartCustomers?->findUserIdFromSub($sub) : null;
    }

    private function cartOwnerMatches(Request $request, ?int $customerId, ?int $cartId = null): bool
    {
        if ($this->cartCustomerId($request) !== $customerId) return false;
        if ($customerId !== null) return true;
        if ($request->hasHeader('Authorization')) return false;
        if ($cartId === null || !CheckoutCartLock::enabled()) return true;
        if ($this->guestCartAccess?->hasGuestCartProof($cartId, $request->getHeaderLine('X-Necklace-Preview-Key')) === true) return true;
        Log::warning('Guest cart access denied: ownership proof is missing.', [
            'cart_id' => $cartId,
            'path' => $request->getUri()->getPath(),
        ]);
        return false;
    }

    public function accountCart(Request $request, Response $response, array $argv): Response
    {
        $customerId = $this->cartCustomerId($request);
        if ($customerId === null) return response(['error' => 'Unauthorized.'], 401);

        try {
            $cartId = filter_var($request->getQueryParams()['cart_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $cart = $cartId !== false ? $this->cartService->openAccountCart($customerId, $cartId) : null;
            $cart ??= $this->cartService->openAccountCart($customerId);
            return response(['customer_id' => $customerId, 'cart' => $cart?->toArray()]);
        } catch (\Exception $error) {
            return response(['error' => 'Account cart unavailable.'], 503);
        }
    }

    public function claimGuestCart(Request $request, Response $response, array $argv): Response
    {
        $customerId = $this->cartCustomerId($request);
        if ($customerId === null) return response(['error' => 'Unauthorized.'], 401);
        $cartId = filter_var($argv['cartId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $key = $request->getHeaderLine('X-Necklace-Preview-Key');
        if ($cartId === false || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
            Log::warning('Guest cart claim denied: ownership proof is missing.', [
                'cart_id' => $cartId === false ? null : $cartId,
                'customer_id' => $customerId,
            ]);
            return response(['error' => 'Guest cart ownership proof is required.'], 403);
        }
        // Native cart writers and checkout must share the same lock as the transfer.
        if (!CheckoutCartLock::enabled() || $this->cartPaymentGuard === null || $this->guestCartAccess === null) {
            return response(['error' => 'Cart association is temporarily unavailable.'], 503);
        }

        try {
            return (new CheckoutCartLock())->run($cartId, function () use ($cartId, $customerId, $key) {
                // Idempotent retry: a cart already owned by this customer is returned
                // as-is, even when an order was already placed on it.
                $cart = $this->cartService->openAccountCart($customerId, $cartId, true);
                if ($cart !== null) {
                    return response(['customer_id' => $customerId, 'cart' => $cart->toArray()]);
                }
                if (!$this->guestCartAccess->hasGuestCartProof($cartId, $key)) {
                    Log::warning('Guest cart claim denied: ownership proof is missing.', [
                        'cart_id' => $cartId,
                        'customer_id' => $customerId,
                    ]);
                    return response(['error' => 'Guest cart ownership could not be verified.'], 403);
                }
                $this->cartPaymentGuard->assertNoPendingMutation($cartId);
                $this->cartPaymentGuard->retireUnpaidSessions($cartId);
                $cart = $this->cartService->claimGuestCart($cartId, $customerId, $key);
                return response(['customer_id' => $customerId, 'cart' => $cart->toArray()]);
            });
        } catch (\Throwable $error) {
            $status = $this->claimFailureStatus($error);
            Log::error('Guest cart association failed.', [
                'cart_id' => $cartId,
                'customer_id' => $customerId,
                'http_status' => $status,
                'exception_type' => get_class($error),
            ]);
            return response(['error' => 'Cart association could not be completed.'], $status);
        }
    }

    /** Infrastructure/transient failures are retryable (503); ownership/state rejections are conflicts (409). */
    private function claimFailureStatus(\Throwable $error): int
    {
        if ($error instanceof PrestashopConnectorException) {
            return $error->httpStatus >= 400 && $error->httpStatus < 500 ? 409 : 503;
        }
        if ($error instanceof \RuntimeException && in_array($error->getMessage(), [
            // CheckoutCartLock contention and CartPaymentGuard rejections.
            'The cart is already being updated.',
            'The cart requires manual reconciliation.',
            'The cart has an existing paid checkout.',
            'The cart has an active gift card reservation.',
            'An earlier checkout requires reconciliation.',
        ], true)) {
            return 409;
        }
        // Lock/Redis/cache unavailability, invalid upstream responses and unknown errors.
        return 503;
    }

    public function getCartList(Request $request, Response $response, array $argv): Response
    {
        $customerId = (int) $argv['customerId'];
        if ($customerId <= 0 || !$this->cartOwnerMatches($request, $customerId)) {
            return response(['error' => 'Cart not found.'], 404);
        }
        $cartList = $this->cartService->getCartListFromUserId((string) $customerId);
        
        if(is_null($cartList)) {
            return response([], 404);
        }

        return response($cartList);

    }

    public function getCart(Request $request, Response $response, array $argv): Response
    {
        $cartId = (int) $argv['cartId'];
        $queryParams = $request->getQueryParams();
        $customerId = isset($queryParams['id_customer']) ? (int) $queryParams['id_customer'] : null;
        $guestId = isset($queryParams['id_guest']) ? (int) $queryParams['id_guest'] : null;

        if ($customerId === null && $guestId === null) {
            return response(['error' => 'Customer ID or guest ID is required to access cart'], 403);
        }

        if ($cartId <= 0 || ($customerId !== null && $guestId !== null) || ($guestId !== null && $guestId <= 0)
            || !$this->cartOwnerMatches($request, $customerId, $cartId)) {
            return response(['error' => 'Cart not found.'], 404);
        }
        $cart = $this->cartService->getCartFromId($cartId, $customerId, $guestId);
        if ($cart === null || (int) ($cart->toArray()['id_customer'] ?? 0) !== ($customerId ?? 0)) {
            return response([], 404);
        }

        return response($cart->toArray());

    }

    public function updateCart(Request $request, Response $response, array $argv): Response
    {
        if (!CheckoutCartLock::enabled()) return $this->updateCartLocked($request, $response, $argv);
        $cartId = filter_var($argv['cartId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($cartId === false || $this->cartPaymentGuard === null) return response(['error' => 'Cart unavailable.'], 503);
        try {
            return (new CheckoutCartLock())->run($cartId, fn () => $this->updateCartLocked($request, $response, $argv));
        } catch (\Throwable $error) {
            return response(['error' => 'Unable to update the cart while checkout is in progress.'], 409);
        }
    }

    private function updateCartLocked(Request $request, Response $response, array $argv): Response
    {
        $payload = $request->getParsedBody();
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Invalid payload format', 400);
        }
        $cartId = $argv['cartId'];
        $isGuest = (bool) ($payload['isGuest'] ?? false);
        $customerId = $payload['customerId'] ?? null;
        if (filter_var($customerId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || !$this->cartOwnerMatches($request, $isGuest ? null : (int) $customerId, (int) $cartId)) {
            return response(['error' => 'Cart not found.'], 404);
        }
        $operation = isset($payload['op']) ? (string) $payload['op'] : 'up';

        if (CheckoutCartLock::enabled()) {
            $existing = $this->cartService->getCartFromId($cartId, $isGuest ? null : $customerId, $isGuest ? $customerId : null);
            if ($existing !== null) $this->retireAndRemoveProtection((int) $cartId, $isGuest ? null : $customerId, $isGuest ? $customerId : null, $existing);
        }

        //find customerId from cookie session
        try {
            $update = fn () => $this->cartService->updateCart($payload, $cartId, $customerId, $isGuest, $operation);
            $cart = CheckoutCartLock::enabled()
                ? $this->cartPaymentGuard->mutate((int) $cartId, 'update_cart', $update)
                : $update();
        } catch (CartUpdateNotFoundException $e) {
            if (CheckoutCartLock::enabled()) throw $e;
            // A 404 can also refer to a product. Only create a cart if the
            // owner-scoped lookup confirms the original cart is unavailable.
            if (($payload['action'] ?? null) !== 'add' || !is_numeric($customerId) || (int) $customerId <= 0) {
                throw $e;
            }
            $existing = $this->cartService->getCartFromId($cartId, $isGuest ? null : $customerId, $isGuest ? $customerId : null);
            if ($existing !== null) {
                throw $e;
            }
            $payload[$isGuest ? 'id_guest' : 'id_customer'] = $customerId;
            $cart = $this->cartService->newCart($payload);
        }
        
        if($cart->failed()) {
            return response([
                "error" => "Failed to create cart",
            ], 500);
        }

        $cartEntity = CartEntity::create($cart->toArray()['data']['cart'], $this->cartService);
        return response($cartEntity->toArray(), 201);
    }

    public function createCart(Request $request, Response $response, array $argv): Response
    {
        $payload = $request->getParsedBody();

        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Invalid payload format', 400);
        }

        $customerId = $this->cartCustomerId($request);
        if ($customerId === null && ($request->hasHeader('Authorization')
                || !empty($payload['id_customer']) || (empty($payload['isGuest']) && !empty($payload['customerId'])))) {
            return response(['error' => 'Unauthorized.'], 401);
        }
        // The authenticated customer always owns a newly created cart.
        if ($customerId !== null) {
            $payload['id_customer'] = $customerId;
            unset($payload['id_guest']);
        }
        $cart = $this->cartService->newCart($payload);

        if($cart->failed()) {
            return response([
                "error" => "Failed to create cart",
            ], 500);
        }

        $cartEntity = CartEntity::create($cart->toArray()['data']['cart'], $this->cartService);
        return response($cartEntity->toArray(), 201);
    }

    public function deleteCart(Request $request, Response $response, array $argv): Response
    {
        if (!CheckoutCartLock::enabled()) return $this->deleteCartLocked($request, $response, $argv);
        $cartId = filter_var($argv['cartId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($cartId === false || $this->cartPaymentGuard === null) return response(['error' => 'Cart unavailable.'], 503);
        try {
            return (new CheckoutCartLock())->run($cartId, fn () => $this->deleteCartLocked($request, $response, $argv));
        } catch (\Throwable $error) {
            return response(['error' => 'Unable to delete the cart while checkout is in progress.'], 409);
        }
    }

    private function deleteCartLocked(Request $request, Response $response, array $argv): Response
    {
        $cartId = $argv['cartId'];
        $cartId = $argv['cartId'];
        $params = $request->getParsedBody();
        $payload = $request->getParsedBody();
        $isGuest = (bool) ($params['isGuest'] ?? false);
        $customerId = !$isGuest ? ($payload['customerId'] ?? null) : null;
        $guestId = $isGuest ? ($payload['customerId'] ?? null) : null;

        if ($customerId === null && $guestId === null) {
            return response(['error' => 'Customer ID or guest ID is required to delete cart'], 403);
        }
        if (filter_var($customerId ?? $guestId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || !$this->cartOwnerMatches($request, $customerId === null ? null : (int) $customerId, (int) $cartId)) {
            return response(['error' => 'Cart not found.'], 404);
        }

        if (CheckoutCartLock::enabled()) {
            $existing = $this->cartService->getCartFromId($cartId, $customerId, $guestId);
            if ($existing === null) return response(['error' => 'Cart not found.'], 404);
            $this->retireAndRemoveProtection((int) $cartId, $customerId, $guestId, $existing);
        }

        $delete = function () use ($cartId, $customerId, $guestId) {
            $result = $this->cartService->deleteCart($cartId, $customerId, $guestId);
            if (CheckoutCartLock::enabled() && $result->failed()) throw new \RuntimeException('Cart deletion is uncertain.');
            return $result;
        };
        $result = CheckoutCartLock::enabled()
            ? $this->cartPaymentGuard->mutate((int) $cartId, 'delete_cart', $delete)
            : $delete();
        
        if($result->failed()) {
            return response([
                "error" => "Failed to delete cart",
            ], 500);
        }

        return response(['message' => 'Cart deleted successfully']);
    }

    private function retireAndRemoveProtection(int $cartId, mixed $customerId, mixed $guestId, CartEntity $cart): void
    {
        $productId = filter_var(env('PURCHASE_PROTECTION_PRODUCT_ID'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($productId === false || $this->cartPaymentGuard === null) throw new \RuntimeException('Protection is not configured.');
        $this->cartPaymentGuard->assertNoPendingMutation($cartId);
        $this->cartPaymentGuard->retireUnpaidSessions($cartId);
        foreach ($cart->toArray()['products'] ?? [] as $product) {
            if ((int) ($product['id_product'] ?? 0) === $productId) {
                $this->cartPaymentGuard->mutate($cartId, 'remove_protection',
                    fn () => $this->cartService->setPurchaseProtection($cartId, $customerId, $guestId, $productId, null));
                return;
            }
        }
    }

    public function getFeaturedCoupons(Request $request, Response $response, array $argv): Response
    {
        $storage = JsonDataStorage::coupon()->fetchAll();
        return response($storage);
    }

    public function getCouponDetail(Request $request, Response $response, array $argv): Response
    {
        $code = (string) ($argv['code'] ?? '');
        $coupon = $this->cartService->getCouponDetail($code);

        if ($coupon === null) {
            return response(['error' => 'Coupon not found'], 404);
        }

        return response($coupon->toArray());
    }

    public function validateCoupon(Request $request, Response $response, array $argv): Response
    {
        $code = (string) ($argv['code'] ?? '');
        $cartId = (string) ($argv['cartId'] ?? '');
        $params = $request->getParsedBody();
        $customerId = isset($params['customer_id']) ? (string) $params['customer_id'] : null;
        $guestId = isset($params['guest_id']) ? (string) $params['guest_id'] : null;

        if ($customerId === null && $guestId === null) {
            return response(['error' => 'Either customer_id or guest_id must be provided as a query parameter'], 400);
        }
        if (($customerId !== null && $guestId !== null)
            || !$this->cartOwnerMatches($request, $customerId === null ? null : (int) $customerId, (int) $cartId)) {
            return response(['error' => 'Cart not found.'], 404);
        }

        $isValid = $this->cartService->validateCoupon($code, $cartId, $customerId, $guestId);
        return response($isValid);
    }

    public function getCartRules(Request $request, Response $response, array $argv): Response
    {
        $cartRuleSettings = file_get_contents(__DIR__ . '/../../../storage/configs/cart_rules.json');
        $rules = json_decode($cartRuleSettings, true);
        $threshold = $this->cartService->shippingPolicy()['free_shipping_threshold'];
        foreach ($rules as $index => &$entry) {
            if (($entry['rule']['rule'] ?? null) === 'free-shipping') {
                if ($threshold <= 0) unset($rules[$index]);
                else {
                    $entry['rule']['conditions']['minimum-spend'] = $threshold;
                    $entry['rule']['conditions']['scope'] = 'manufacturer';
                }
            }
        }
        unset($entry);
        $cartRules = CartRuleEntity::create(array_values($rules), $this->cartService);
        return response($cartRules->toArray());
    }

    protected function validateCartPayload(array $payload): bool
    {
        $requiredFields = [
            'id_customer',
            'id_currency',
            'id_lang',
            'id_carrier',
            'replace_products',
            'id_address_delivery',
            'id_address_invoice',
            'products',
        ];

        foreach ($requiredFields as $field) {
            if (!array_key_exists($field, $payload)) {
                throw new \InvalidArgumentException("Missing required field: {$field}", 400);
            }
        }

        $intFields = [
            'id_customer',
            'id_currency',
            'id_lang',
            'id_carrier',
            'id_address_delivery',
            'id_address_invoice',
        ];

        foreach ($intFields as $field) {
            if (!is_int($payload[$field]) || $payload[$field] <= 0) {
                throw new \InvalidArgumentException("Field {$field} must be a positive integer", 400);
            }
        }

        if (!is_bool($payload['replace_products'])) {
            throw new \InvalidArgumentException('Field replace_products must be a boolean', 400);
        }

        if (!is_array($payload['products']) || count($payload['products']) === 0) {
            throw new \InvalidArgumentException('Field products must be a non-empty array', 400);
        }

        foreach ($payload['products'] as $index => $product) {
            if (!is_array($product)) {
                throw new \InvalidArgumentException("Product at index {$index} must be an object", 400);
            }

            $requiredProductFields = ['id_product', 'id_product_attribute', 'quantity'];
            foreach ($requiredProductFields as $productField) {
                if (!array_key_exists($productField, $product)) {
                    throw new \InvalidArgumentException("Missing required product field {$productField} at index {$index}", 400);
                }
            }

            if (!is_int($product['id_product']) || $product['id_product'] <= 0) {
                throw new \InvalidArgumentException("Field id_product at index {$index} must be a positive integer", 400);
            }

            if (!is_int($product['id_product_attribute']) || $product['id_product_attribute'] < 0) {
                throw new \InvalidArgumentException("Field id_product_attribute at index {$index} must be an integer >= 0", 400);
            }

            if (!is_int($product['quantity']) || $product['quantity'] <= 0) {
                throw new \InvalidArgumentException("Field quantity at index {$index} must be a positive integer", 400);
            }
        }

        return true;
    }

    /**
     * Upselling cart with a new product
     * @param Request $request
     * @return void
     */
    public function upsellingCart(Request $request): Response
    {
        $payload = $request->getQueryParams();
        $idManufacturer = $payload['manufacturer'];
        $pagination = [
            'page' => 1,
            'limit' => 3
        ];
        $missingAmount = 20; // $payload['missing_amount'];

        // get product of the specified manufacturer that can fulfill the missing amount
        $filter = new Filter([
            'price' => ['gte' => $missingAmount],
        ]);
        $productList = $this->cartService->getProductByManufacture($idManufacturer, null, $pagination, 'price_ASC', $filter);
        if($productList->count() === 0) {
            return response(['products' => []]);
        }

        return response(['products' => $productList->toArray()]);

    }

}
