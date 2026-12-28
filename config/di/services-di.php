<?php

$container->set(\PS\Webservice\Service\PickupPoints\InpostCheckout::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\PickupPoints\InpostCheckout(
        $capsule->getConnection(),
        \PS\Webservice\Service\PickupPoints\InpostCheckout::parseCarrierIds((string) env('INPOST_CARRIER_IDS', '')),
        (int) env('INPOST_CATALOG_MAX_AGE_HOURS', 72)
    );
});

$container->set(\PS\Webservice\Service\PickupPoints\InpostCatalog::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\PickupPoints\InpostCatalog(new \GuzzleHttp\Client(), $capsule->getConnection());
});

$container->set(\PS\Webservice\Service\GiftCard\GiftCardClient::class, function ($c) {
    return new \PS\Webservice\Service\GiftCard\GiftCardClient(
        new \GuzzleHttp\Client(),
        (string) env('GIFT_CARD_API_URL', ''),
        (string) env('GIFT_CARD_API_KEY', ''),
        \PS\Webservice\Service\GiftCard\GiftCardClient::verifyTlsForEnvironment(
            (string) env('APP_ENV', 'production'), env('GIFT_CARD_ALLOW_INSECURE_TLS', false)
        ),
    );
});

$container->set(\PS\Webservice\Service\GiftCard\GiftCardSettlementService::class, function ($c) {
    return new \PS\Webservice\Service\GiftCard\GiftCardSettlementService(
        $c->get(\PS\Webservice\Service\GiftCard\GiftCardClient::class),
        $c->get(\PS\Webservice\Service\Payments\CheckoutSnapshotService::class),
        $c->get(\PS\Webservice\Service\PS\Order::class),
        $c->get(\PS\Webservice\Service\Payments\StripeConnectService::class),
        $c->get(\PS\Webservice\Service\Financial\FinancialLedgerService::class),
        $c->get(\PS\Webservice\Service\Financial\SellerSaleNotificationService::class),
    );
});

$container->set(\PS\Webservice\Service\HttpService::class, function ($c) {
    $webserviceConfig = new \PS\Webservice\Domain\Object\WebserviceConfig(
        domain: env('PS_BASE_URL') . '/api',
        headers: [
            "Output-Format" => "JSON",
            'Host' => 'aidyis-prod-backoffice.dolcezampa.com',
	        'Content-Type' => 'application/json',
	        'Accept' => 'application/json',
	        'X-WS-Key' => env('WEBSERVICE_KEY'),
	        'Authorization' => 'Basic ' . base64_encode(env('WEBSERVICE_KEY') . ':')
        ]
    );
    return new \PS\Webservice\Service\HttpService($webserviceConfig);
});

$container->set(\Elastic\Elasticsearch\ClientBuilder::class, function ($c) {
    $client = Elastic\Elasticsearch\ClientBuilder::create()
        ->setHosts([env('ELASTICH_HOST')]) // Indirizzo del server ES
        ->build();
    return $client;
}); 


$container->set(\PS\Webservice\Service\PS\Product::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    $service = new \PS\Webservice\Service\PS\Product(
        $httpService,
        $c->get(\PS\Webservice\Service\AdminApi\TransportSelector::class),
        $c->get(\PS\Webservice\Service\AdminApi\CategoryAdminApiAdapter::class),
    );
    $service->addRepository(
        $c->get(\PS\Webservice\Repositories\PrestashopRepository::class)
    );
    return $service;
});

$container->set(\PS\Webservice\Service\Promotions\PromotionService::class, function ($c) {
    return new \PS\Webservice\Service\Promotions\PromotionService(
        $c->get(\PS\Webservice\Service\PS\Product::class)
    );
});

$container->set(\PS\Webservice\Service\Financial\FinancialLedgerService::class, function ($c) {
    return new \PS\Webservice\Service\Financial\FinancialLedgerService(
        $c->get(\PS\Webservice\Repositories\FinancialTransactionRepository::class)
    );
});

$container->set(\PS\Webservice\Service\Financial\FinancialOrderReconciliationService::class, function ($c) {
    return new \PS\Webservice\Service\Financial\FinancialOrderReconciliationService(
        $c->get(\PS\Webservice\Repositories\FinancialTransactionRepository::class),
        $c->get(\PS\Webservice\Repositories\FinancialCommissionSnapshotRepository::class),
    );
});

$container->set(\PS\Webservice\Service\Financial\FinancialReportService::class, function ($c) {
    return new \PS\Webservice\Service\Financial\FinancialReportService(
        $c->get(\PS\Webservice\Repositories\FinancialTransactionRepository::class)
    );
});

$container->set(\PS\Webservice\Service\Financial\FinancialAnalyticsService::class, function ($c) {
    return new \PS\Webservice\Service\Financial\FinancialAnalyticsService(
        $c->get(\PS\Webservice\Repositories\FinancialTransactionRepository::class),
    );
});

$container->set(\PS\Webservice\Service\Financial\EmployeeFinancialAuthService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Financial\EmployeeFinancialAuthService($capsule);
});

$container->set(\PS\Webservice\Service\Financial\FinancialExpenseService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Financial\FinancialExpenseService(
        $c->get(\PS\Webservice\Service\Financial\FinancialLedgerService::class),
        $capsule,
    );
});

$container->set(\PS\Webservice\Service\Financial\FinancialOrderBackfillService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Financial\FinancialOrderBackfillService(
        $capsule,
        $c->get(\PS\Webservice\Service\Financial\FinancialLedgerService::class),
    );
});

$container->set(\PS\Webservice\Service\Financial\CommissionCalculator::class, function ($c) {
    return new \PS\Webservice\Service\Financial\CommissionCalculator();
});

$container->set(\PS\Webservice\Service\Financial\CommissionSnapshotService::class, function ($c) {
    return new \PS\Webservice\Service\Financial\CommissionSnapshotService(
        $c->get(\PS\Webservice\Service\Financial\CommissionCalculator::class),
        $c->get(\PS\Webservice\Repositories\FinancialCommissionSnapshotRepository::class),
    );
});

$container->set(\PS\Webservice\Service\Financial\WeeklySellerFinancialSummaryService::class, function ($c) {
    return new \PS\Webservice\Service\Financial\WeeklySellerFinancialSummaryService(
        $c->get(\PS\Webservice\Repositories\FinancialTransactionRepository::class),
    );
});

$container->set(\PS\Webservice\Service\Financial\SellerSaleNotificationService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Financial\SellerSaleNotificationService(
        $capsule,
        $c->get(\PS\Webservice\Service\MailerInterface::class),
    );
});

$container->set(\PS\Webservice\Service\PS\Image::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    return new \PS\Webservice\Service\PS\Image($httpService);
});

$container->set(\PS\Webservice\Service\PS\Customer::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    return new \PS\Webservice\Service\PS\Customer($httpService);
});

$container->set(\PS\Webservice\Service\PS\Category::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    return new \PS\Webservice\Service\PS\Category(
        $httpService,
        $c->get(\PS\Webservice\Service\AdminApi\TransportSelector::class),
        $c->get(\PS\Webservice\Service\AdminApi\CategoryAdminApiAdapter::class),
    );
});

$container->set(\PS\Webservice\Service\PS\Cart::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    return new \PS\Webservice\Service\PS\Cart($httpService);
});

$container->set(\PS\Webservice\Service\PS\Order::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    return new \PS\Webservice\Service\PS\Order($httpService);
});

$container->set(\PS\Webservice\Service\PS\Brand::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    $service = new \PS\Webservice\Service\PS\Brand(
        $httpService,
        $c->get(\PS\Webservice\Service\AdminApi\TransportSelector::class),
        $c->get(\PS\Webservice\Service\AdminApi\CategoryAdminApiAdapter::class),
        $c->get(\PS\Webservice\Service\AdminApi\ManufacturerAdminApiAdapter::class),
    );
    $service->addRepository(
        $c->get(\PS\Webservice\Repositories\PrestashopRepository::class)
    );
    return $service;
});

$container->set(\PS\Webservice\Service\PS\Carrier::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    return new \PS\Webservice\Service\PS\Carrier($httpService);
});

$container->set(\PS\Webservice\Service\PS\Cms::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    return new \PS\Webservice\Service\PS\Cms($httpService);
});

$container->set(\PS\Webservice\Service\PS\PsModule::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    return new \PS\Webservice\Service\PS\PsModule($httpService);
});

$container->set(\PS\Webservice\Service\PS\PrestashopService::class, function ($c) {
    $httpService = $c->get(\PS\Webservice\Service\HttpService::class);
    return new \PS\Webservice\Service\PS\PrestashopService(
        $httpService,
        $c->get(\PS\Webservice\Service\AdminApi\TransportSelector::class),
        $c->get(\PS\Webservice\Service\AdminApi\CategoryAdminApiAdapter::class),
        $c->get(\PS\Webservice\Service\AdminApi\ManufacturerAdminApiAdapter::class),
    );
});

// CORREZIONE: da get() a set()
$container->set(\PS\Webservice\Service\Auth\AuthService::class, function($c) {
    return new \PS\Webservice\Service\Auth\AuthService(
        $c->get(\PS\Webservice\Service\PS\Mailer::class)
    );
});

// CORREZIONE: da get() a set()
$container->set(\PS\Webservice\Service\PS\Mailer::class, function($c) {
    return new \PS\Webservice\Service\PS\Mailer($c->get(\PS\Webservice\Service\HttpService::class));
});

/** CONTROLLERS */


$container->set(\PS\Webservice\Service\Payments\PaymentService::class, function ($c) {
    $payment = new \PS\Webservice\Service\Payments\PaymentService(
        null,
        $c->get(\PS\Webservice\Service\Payments\CheckoutSnapshotService::class),
        $c->get(\PS\Webservice\Service\Payments\StripeCheckoutCustomerService::class),
    );
    $payment->setApiKey(env('STRIPE_API_KEY'));
    return $payment;
});

$container->set(\PS\Webservice\Service\Payments\CheckoutSnapshotService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Payments\CheckoutSnapshotService($capsule);
});

$container->set(\PS\Webservice\Service\Payments\StripeCheckoutCustomerService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Payments\StripeCheckoutCustomerService($capsule);
});

$container->set(\PS\Webservice\Service\Payments\StripeConnectService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Payments\StripeConnectService(
        $capsule,
        $c->get(\PS\Webservice\Service\Financial\FinancialLedgerService::class),
    );
});

$container->set(\PS\Webservice\Service\Payments\StripeConnectPayoutService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Payments\StripeConnectPayoutService($capsule);
});

$container->set(\PS\Webservice\Service\Payments\StripePayoutOrderReconciliationService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Payments\StripePayoutOrderReconciliationService($capsule);
});

$container->set(\PS\Webservice\Service\Payments\StripeManualPayoutAttributionService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\Payments\StripeManualPayoutAttributionService($capsule);
});


$container->set(\PS\Webservice\Service\OpenAIService::class, function ($c) {
    return new \PS\Webservice\Service\OpenAIService(
        env('OPENAI_API_KEY', ''),
        imageModel: env('OPENAI_IMAGE_MODEL', \PS\Webservice\Service\OpenAIService::DEFAULT_IMAGE_MODEL)
    );
});

$container->set(\PS\Webservice\Service\RedisQueue::class, function ($c) {
    $redis = new \Predis\Client(
        [
            'scheme' => env('CACHE_REDIS_SCHEME', 'tcp'),
            'host'   => env('CACHE_REDIS_HOST', '127.0.0.1'),
            'port'   => (int) env('CACHE_REDIS_PORT', 6379),
        ],
        [
            'parameters' => [
                'password' => env('CACHE_REDIS_PASSWORD', ''),
                'database' => (int) env('QUEUE_REDIS_DATABASE', 11),
            ],
        ]
    );
    return new \PS\Webservice\Service\RedisQueue($redis);
});

$container->set(\PS\Webservice\Service\MailjetService::class, function ($c) {
	    $webserviceConfig = new \PS\Webservice\Domain\Object\WebserviceConfig(
        domain: 'https://api.mailjet.com',
        headers: [
	        'Content-Type' => 'application/json',
	        'Accept' => 'application/json',
	        'Authorization'=> 'Basic '. base64_encode(env('MAILJET_API_KEY').':'.env('MAILJET_SECRET_KEY'))
        ]
    );
	$httpService = new \PS\Webservice\Service\HttpService($webserviceConfig);
	return new \PS\Webservice\Service\MailjetService($httpService);
});

$container->set(\PS\Webservice\Service\NewsletterTrackingConsentService::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Service\NewsletterTrackingConsentService(
        $capsule->getConnection(),
        $c->get(\PS\Webservice\Service\MailjetService::class),
    );
});

$container->set(\PS\Webservice\Service\ElkService::class, function($c) {
    return new \PS\Webservice\Service\ElkService(
        $c->get(\Elastic\Elasticsearch\ClientBuilder::class),
        $c->get(\PS\Webservice\Service\PS\Product::class)
    );
});

$container->set(\PS\Webservice\Service\Withdrawal\WithdrawalService::class, function ($c) use ($capsule) {
    $siteUrl = (string) env('WITHDRAWAL_SITE_URL', 'https://www.dolcezampa.com');
    $parsed = parse_url($siteUrl);
    if (!is_array($parsed) || ($parsed['scheme'] ?? '') !== 'https' || empty($parsed['host']) || isset($parsed['user']) || isset($parsed['query']) || isset($parsed['fragment'])) {
        throw new \RuntimeException('WITHDRAWAL_SITE_URL must be a trusted HTTPS frontend URL.');
    }
    return new \PS\Webservice\Service\Withdrawal\WithdrawalService(
        $capsule->getConnection(),
        new \PS\Webservice\Service\Withdrawal\WithdrawalCipher((string) env('APP_KEY', '')),
        fn (string $email, string $kind, array $payload) => $c->get(\PS\Webservice\Service\PS\Mailer::class)->sendWithdrawalMail($email, $kind, $payload),
        $siteUrl,
        (string) env('WITHDRAWAL_SUPPORT_EMAIL', ''),
    );
});

/** Admin API PrestaShop 9.2 (DZ-149): core client only, no operation enabled by default.
 *  fromEnvironment() never throws on missing env: the config is simply not configured,
 *  and AccessTokenManager/AdminApiClient raise AdminApiConfigurationException only when used. */
$container->set(\PS\Webservice\Service\AdminApi\AdminApiConfig::class, function ($c) {
    return \PS\Webservice\Service\AdminApi\AdminApiConfig::fromEnvironment();
});

$container->set(\PS\Webservice\Service\AdminApi\AccessTokenManager::class, function ($c) {
    return new \PS\Webservice\Service\AdminApi\AccessTokenManager(
        $c->get(\PS\Webservice\Service\AdminApi\AdminApiConfig::class),
        new \GuzzleHttp\Client(),
    );
});

$container->set(\PS\Webservice\Service\AdminApi\AdminApiClient::class, function ($c) {
    return new \PS\Webservice\Service\AdminApi\AdminApiClient(
        $c->get(\PS\Webservice\Service\AdminApi\AdminApiConfig::class),
        new \GuzzleHttp\Client(),
        $c->get(\PS\Webservice\Service\AdminApi\AccessTokenManager::class),
    );
});

$container->set(\PS\Webservice\Service\AdminApi\TransportSelector::class, function ($c) {
    return new \PS\Webservice\Service\AdminApi\TransportSelector(
        $c->get(\PS\Webservice\Service\AdminApi\AdminApiConfig::class),
    );
});

// DZ-150: categories.get adapter; transport choice stays in TransportSelector (fail-closed).
$container->set(\PS\Webservice\Service\AdminApi\CategoryAdminApiAdapter::class, function ($c) {
    return new \PS\Webservice\Service\AdminApi\CategoryAdminApiAdapter(
        $c->get(\PS\Webservice\Service\AdminApi\AdminApiClient::class),
        $c->get(\PS\Webservice\Service\AdminApi\AdminApiConfig::class),
    );
});

// DZ-159: manufacturers.list adapter; transport choice stays in TransportSelector (fail-closed).
$container->set(\PS\Webservice\Service\AdminApi\ManufacturerAdminApiAdapter::class, function ($c) {
    return new \PS\Webservice\Service\AdminApi\ManufacturerAdminApiAdapter(
        $c->get(\PS\Webservice\Service\AdminApi\AdminApiClient::class),
        $c->get(\PS\Webservice\Service\AdminApi\AdminApiConfig::class),
        $c->get(\PS\Webservice\Service\AdminApi\AdminApiPaginator::class),
    );
});

$container->set(\PS\Webservice\Service\AdminApi\AdminApiPaginator::class, function ($c) {
    return new \PS\Webservice\Service\AdminApi\AdminApiPaginator(
        $c->get(\PS\Webservice\Service\AdminApi\AdminApiClient::class),
    );
});
