<?php

$container->set(\PS\Webservice\Http\Controller\WishlistController::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Http\Controller\WishlistController($capsule->getConnection());
});

$container->set(\PS\Webservice\Http\Controller\InpostPointsController::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Http\Controller\InpostPointsController($capsule->getConnection(), (int) env('INPOST_CATALOG_MAX_AGE_HOURS', 72), $c->get(\PS\Webservice\Service\PickupPoints\InpostCheckout::class)->carrierIds());
});

$container->set(\PS\Webservice\Http\Controller\ProductController::class, function ($c) {
    $productService = $c->get(\PS\Webservice\Service\PS\Product::class);
    $promotionService = $c->get(\PS\Webservice\Service\Promotions\PromotionService::class);
    $elkService = $c->get(\PS\Webservice\Service\ElkService::class);
    $aiService = $c->get(\PS\Webservice\Service\OpenAIService::class);
    return new \PS\Webservice\Http\Controller\ProductController($productService, $promotionService, $elkService, $aiService);
});

$container->set(\PS\Webservice\Http\Controller\CategoryController::class, function ($c) {
    $categoryService = $c->get(\PS\Webservice\Service\PS\Category::class);
    return new \PS\Webservice\Http\Controller\CategoryController($categoryService);
});

$container->set(\PS\Webservice\Http\Controller\BrandController::class, function ($c) {
    $categoryService = $c->get(\PS\Webservice\Service\PS\Brand::class);
    return new \PS\Webservice\Http\Controller\BrandController($categoryService);
});

$container->set(\PS\Webservice\Http\Controller\CustomerController::class, function ($c) {
    $customerService = $c->get(\PS\Webservice\Service\PS\Customer::class);
    $authService = $c->get(\PS\Webservice\Service\Auth\AuthService::class);
    $repository = $c->get(\PS\Webservice\Repositories\PrestashopRepository::class);
    $mailer =   $c->get(\PS\Webservice\Service\PS\Mailer::class);
    $mailjet = $c->get(\PS\Webservice\Service\MailjetService::class);
    return new \PS\Webservice\Http\Controller\CustomerController(
        $customerService,
        $authService,
        $repository,
        $mailer,
        $mailjet,
        $c->get(\PS\Webservice\Service\NewsletterTrackingConsentService::class),
    );
});

$container->set(\PS\Webservice\Http\Controller\CartController::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Http\Controller\CartController(
        $c->get(\PS\Webservice\Service\PS\Cart::class),
        \PS\Webservice\Service\PurchaseProtection\CheckoutCartLock::enabled() ? new \PS\Webservice\Service\PurchaseProtection\CartPaymentGuard(
            $capsule, $c->get(\PS\Webservice\Service\Payments\PaymentService::class)
        ) : null,
        $c->get(\PS\Webservice\Repositories\PrestashopRepository::class),
        $c->get(\PS\Webservice\Service\Necklace\NecklacePreviewAccess::class),
    );
});

$container->set(\PS\Webservice\Http\Controller\OrderController::class, function ($c) use ($capsule) {
    $orderService = $c->get(\PS\Webservice\Service\PS\Order::class);
    $payment = $c->get(\PS\Webservice\Service\Payments\PaymentService::class);
    $repository = $c->get(\PS\Webservice\Repositories\PrestashopRepository::class);
    return new \PS\Webservice\Http\Controller\OrderController(
        $orderService,
        $payment,
        $repository,
        $c->get(\PS\Webservice\Service\Payments\CheckoutSnapshotService::class),
        fn () => $c->get(\PS\Webservice\Service\GiftCard\GiftCardClient::class),
        fn () => $c->get(\PS\Webservice\Service\GiftCard\GiftCardSettlementService::class),
        new \PS\Webservice\Service\GiftCard\GiftCardCheckoutRateLimiter(),
        $c->get(\PS\Webservice\Service\PickupPoints\InpostCheckout::class),
        new \PS\Webservice\Service\PurchaseProtection\CartPaymentGuard($capsule, $payment),
        $c->get(\PS\Webservice\Service\Necklace\NecklacePreviewAccess::class),
    );
});

$container->set(\PS\Webservice\Http\Controller\FinancialReconciliationController::class, function ($c) {
    return new \PS\Webservice\Http\Controller\FinancialReconciliationController(
        $c->get(\PS\Webservice\Service\Financial\FinancialOrderReconciliationService::class),
    );
});

$container->set(\PS\Webservice\Http\Controller\FinancialReportController::class, function ($c) {
    return new \PS\Webservice\Http\Controller\FinancialReportController(
        $c->get(\PS\Webservice\Service\Financial\FinancialReportService::class)
    );
});

$container->set(\PS\Webservice\Http\Controller\FinancialAnalyticsController::class, function ($c) {
    return new \PS\Webservice\Http\Controller\FinancialAnalyticsController(
        $c->get(\PS\Webservice\Service\Financial\FinancialAnalyticsService::class),
    );
});

$container->set(\PS\Webservice\Http\Controller\FinancialExpenseController::class, function ($c) {
    return new \PS\Webservice\Http\Controller\FinancialExpenseController(
        $c->get(\PS\Webservice\Service\Financial\FinancialExpenseService::class),
    );
});

$container->set(\PS\Webservice\Http\Controller\FinancialEmployeeAuthController::class, function ($c) {
    return new \PS\Webservice\Http\Controller\FinancialEmployeeAuthController(
        $c->get(\PS\Webservice\Service\Financial\EmployeeFinancialAuthService::class),
    );
});

$container->set(\PS\Webservice\Http\Controller\Seller\SellerController::class, function ($c) {
    $authService = $c->get(\PS\Webservice\Service\Auth\AuthService::class);
    $prestashopService = $c->get(\PS\Webservice\Service\PS\PrestashopService::class);
    $mailer = $c->get(\PS\Webservice\Service\PS\Mailer::class);
    $repository = $c->get(\PS\Webservice\Repositories\ManufacturerRepository::class);
    $product = $c->get(\PS\Webservice\Service\PS\Product::class);
    $mailjet = $c->get(\PS\Webservice\Service\MailjetService::class);
    $promotionService = $c->get(\PS\Webservice\Service\Promotions\PromotionService::class);
    return new \PS\Webservice\Http\Controller\Seller\SellerController($authService, $prestashopService,$mailer, $repository, $product, $mailjet, $promotionService);
});

$container->set(\PS\Webservice\Http\Controller\Seller\StripeConnectController::class, function ($c) {
    return new \PS\Webservice\Http\Controller\Seller\StripeConnectController(
        $c->get(\PS\Webservice\Service\Payments\StripeConnectService::class),
    );
});

// CORREZIONE: $currierService → $carrierService
$container->set(\PS\Webservice\Http\Controller\CarrierController::class, function ($c) {
    $carrierService = $c->get(\PS\Webservice\Service\PS\Carrier::class);
    return new \PS\Webservice\Http\Controller\CarrierController($carrierService);
});

$container->set(\PS\Webservice\Http\Controller\StripeWebhookController::class, function ($c) {
    $orderService = $c->get(\PS\Webservice\Service\PS\Order::class);
    $mailjet = $c->get(\PS\Webservice\Service\MailjetService::class);
    $payment = $c->get(\PS\Webservice\Service\Payments\PaymentService::class);
    $mailer = $c->get(\PS\Webservice\Service\PS\Mailer::class);
    $promotionService = $c->get(\PS\Webservice\Service\Promotions\PromotionService::class);
    $financialLedger = $c->get(\PS\Webservice\Service\Financial\FinancialLedgerService::class);
    $sellerSaleNotifications = $c->get(\PS\Webservice\Service\Financial\SellerSaleNotificationService::class);
    $stripeConnect = $c->get(\PS\Webservice\Service\Payments\StripeConnectService::class);
    return new \PS\Webservice\Http\Controller\StripeWebhookController($orderService, $mailjet, $payment, $mailer, null, $promotionService, $financialLedger, $sellerSaleNotifications, $stripeConnect, $c->get(\PS\Webservice\Service\Payments\CheckoutSnapshotService::class),
        fn () => $c->get(\PS\Webservice\Service\GiftCard\GiftCardSettlementService::class),
        fn () => $c->get(\PS\Webservice\Service\GiftCard\GiftCardClient::class),
        $c->get(\PS\Webservice\Service\Payments\StripeConnectPayoutService::class));
});

$container->set(\PS\Webservice\Http\Controller\CmsController::class, function ($c) {
    $orderService = $c->get(\PS\Webservice\Service\PS\Cms::class);
    return new \PS\Webservice\Http\Controller\CmsController($orderService);
});

$container->set(\PS\Webservice\Http\Controller\PrestashopController::class, function ($c) {
    $orderService = $c->get(\PS\Webservice\Service\PS\PsModule::class);
    $mailjet = $c->get(\PS\Webservice\Service\MailjetService::class);
    $mailer = $c->get(\PS\Webservice\Service\PS\Mailer::class);
    return new \PS\Webservice\Http\Controller\PrestashopController($orderService,$mailjet,$mailer);
});

$container->set(\PS\Webservice\Http\Controller\PrestashopProductWebhookController::class, function ($c) {
    $openAIService  = $c->get(\PS\Webservice\Service\OpenAIService::class);
    $productService = $c->get(\PS\Webservice\Service\PS\Product::class);
    $queue          = $c->get(\PS\Webservice\Service\RedisQueue::class);
    return new \PS\Webservice\Http\Controller\PrestashopProductWebhookController($openAIService, $productService, $queue);
});

$container->set(\PS\Webservice\Http\Controller\PetProfessionalServiceController::class, function ($c) {
    return new \PS\Webservice\Http\Controller\PetProfessionalServiceController();
});

$container->set(\PS\Webservice\Http\Controller\WithdrawalController::class, function ($c) {
    return new \PS\Webservice\Http\Controller\WithdrawalController($c->get(\PS\Webservice\Service\Withdrawal\WithdrawalService::class));
});

$container->set(\PS\Webservice\Service\Necklace\NecklacePreviewAccess::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Necklace\NecklacePreviewAccess($capsule->getConnection());
});
$container->set(\PS\Webservice\Http\Controller\NecklacePreviewController::class, function ($c) {
    return new \PS\Webservice\Http\Controller\NecklacePreviewController(
        new \PS\Webservice\Service\Necklace\NecklacePreviewService(
            new \PS\Webservice\Service\Necklace\NecklacePreviewGateway($c->get(\PS\Webservice\Service\HttpService::class)),
            $c->get(\PS\Webservice\Service\OpenAIService::class)
        ), $c->get(\PS\Webservice\Service\Necklace\NecklacePreviewAccess::class)
    );
});
