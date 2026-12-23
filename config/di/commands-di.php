<?php

// Definizioni di Dependency Injection per i comandi Symfony Console.

$container->set(\PS\Webservice\Commands\SendOrderDelayMailCommand::class, function ($c) {
    return new \PS\Webservice\Commands\SendOrderDelayMailCommand(
        $c->get(\PS\Webservice\Repositories\OrderDelayNotificationRepository::class),
        $c->get(\PS\Webservice\Service\MailerInterface::class)
    );
});

$container->set('sitemap.http', function () { return new \GuzzleHttp\Client(); });
$container->set(\PS\Webservice\Commands\GenerateSitemap::class, function ($c) {
    return new \PS\Webservice\Commands\GenerateSitemap(
        $c->get('sitemap.http'), (string) env('SITEMAP_CRON_URL', '')
    );
});

$container->set(\PS\Webservice\Commands\ReconcileStripeFeesCommand::class, function ($c) {
    return new \PS\Webservice\Commands\ReconcileStripeFeesCommand($c->get(\PS\Webservice\Http\Controller\StripeWebhookController::class));
});

$container->set(\PS\Webservice\Commands\BackfillStripeConnectPayoutsCommand::class, function ($c) {
    return new \PS\Webservice\Commands\BackfillStripeConnectPayoutsCommand($c->get(\PS\Webservice\Service\Payments\StripeConnectPayoutService::class));
});

$container->set(\PS\Webservice\Commands\ReconcileStripePayoutOrdersCommand::class, function ($c) {
    return new \PS\Webservice\Commands\ReconcileStripePayoutOrdersCommand($c->get(\PS\Webservice\Service\Payments\StripePayoutOrderReconciliationService::class));
});

$container->set(\PS\Webservice\Commands\ManualStripePayoutAttributionCommand::class, function ($c) {
    return new \PS\Webservice\Commands\ManualStripePayoutAttributionCommand($c->get(\PS\Webservice\Service\Payments\StripeManualPayoutAttributionService::class));
});

$container->set(\PS\Webservice\Commands\SyncInpostPointsCommand::class, function ($c) {
    return new \PS\Webservice\Commands\SyncInpostPointsCommand($c->get(\PS\Webservice\Service\PickupPoints\InpostCatalog::class));
});

$container->set(\PS\Webservice\Service\MailerInterface::class, \DI\get(\PS\Webservice\Service\PS\Mailer::class));

$container->set(\PS\Webservice\Commands\GiftCardMaintenanceCommand::class, function ($c) {
    return new \PS\Webservice\Commands\GiftCardMaintenanceCommand(
        $c->get(\PS\Webservice\Commands\Scheduler\GiftCardMaintenanceMessageHandler::class)
    );
});

$container->set(\PS\Webservice\Commands\SendReviewRequestMailCommand::class, function ($c) {
    return new \PS\Webservice\Commands\SendReviewRequestMailCommand(
        $c->get(\PS\Webservice\Service\MailerInterface::class),
        $c->get(\PS\Webservice\Service\RedisQueue::class)
    );
});

$container->set(\PS\Webservice\Commands\ResetCustomerPasswordCommand::class, function ($c) {
    return new \PS\Webservice\Commands\ResetCustomerPasswordCommand(
        $c->get(\PS\Webservice\Service\MailerInterface::class)
    );
});

$container->set(\PS\Webservice\Commands\SendWeeklySellerFinancialSummaryCommand::class, function ($c) {
    return new \PS\Webservice\Commands\SendWeeklySellerFinancialSummaryCommand(
        $c->get(\PS\Webservice\Service\Financial\WeeklySellerFinancialSummaryService::class),
        $c->get(\PS\Webservice\Repositories\WeeklySellerSummaryRecipientRepository::class),
        $c->get(\PS\Webservice\Repositories\WeeklySellerSummaryDeliveryRepository::class),
        $c->get(\PS\Webservice\Service\MailerInterface::class),
    );
});

$container->set(\PS\Webservice\Commands\BackfillFinancialOrdersCommand::class, function ($c) {
    return new \PS\Webservice\Commands\BackfillFinancialOrdersCommand(
        $c->get(\PS\Webservice\Service\Financial\FinancialOrderBackfillService::class),
    );
});

$container->set(\PS\Webservice\Commands\RetrySellerSaleNotificationsCommand::class, function ($c) {
    return new \PS\Webservice\Commands\RetrySellerSaleNotificationsCommand(
        $c->get(\PS\Webservice\Service\Financial\SellerSaleNotificationService::class)
    );
});

$container->set(\PS\Webservice\Commands\SendSellerSaleNotificationCommand::class, function ($c) use ($capsule) {
    return new \PS\Webservice\Commands\SendSellerSaleNotificationCommand(
        $capsule,
        $c->get(\PS\Webservice\Service\Financial\SellerSaleNotificationService::class)
    );
});

$container->set(\PS\Webservice\Commands\RetryPendingStripeConnectTransfersCommand::class, function ($c) {
    return new \PS\Webservice\Commands\RetryPendingStripeConnectTransfersCommand(
        $c->get(\PS\Webservice\Service\Payments\StripeConnectService::class)
    );
});

$container->set(\PS\Webservice\Commands\RetryQueuedStripeConnectTransferAllocationsCommand::class, function ($c) {
    return new \PS\Webservice\Commands\RetryQueuedStripeConnectTransferAllocationsCommand(
        $c->get(\PS\Webservice\Service\Payments\StripeConnectService::class)
    );
});

$container->set(\PS\Webservice\Commands\RecoverStripeConnectTransferAllocationCommand::class, function ($c) {
    return new \PS\Webservice\Commands\RecoverStripeConnectTransferAllocationCommand(
        $c->get(\PS\Webservice\Service\Payments\StripeConnectService::class)
    );
});

$container->set(\PS\Webservice\Commands\RetryPendingStripeConnectRefundReversalsCommand::class, function ($c) {
    return new \PS\Webservice\Commands\RetryPendingStripeConnectRefundReversalsCommand(
        $c->get(\PS\Webservice\Service\Payments\StripeConnectService::class)
    );
});

$container->set(\PS\Webservice\Commands\ElasticSearch\CreateIndexElk::class, function ($c) {
    return new \PS\Webservice\Commands\ElasticSearch\CreateIndexElk(
        $c->get(\Elastic\Elasticsearch\ClientBuilder::class),
        $c->get(\PS\Webservice\Service\ElkService::class),
    );
});

$container->set(\PS\Webservice\Commands\ElasticSearch\IndexBulkProduct::class, function ($c) {
    return new \PS\Webservice\Commands\ElasticSearch\IndexBulkProduct(
        $c->get(\Elastic\Elasticsearch\ClientBuilder::class),
        $c->get(\PS\Webservice\Service\ElkService::class),
        $c->get(\PS\Webservice\Service\RedisQueue::class)
    );
});

$container->set(\PS\Webservice\Commands\ElasticSearch\AuditProductIndex::class, function ($c) {
    return new \PS\Webservice\Commands\ElasticSearch\AuditProductIndex(
        $c->get(\Elastic\Elasticsearch\ClientBuilder::class)
    );
});

$container->set(\PS\Webservice\Commands\ElasticSearch\IndexProduct::class, function ($c) {
    return new \PS\Webservice\Commands\ElasticSearch\IndexProduct(
        $c->get(\Elastic\Elasticsearch\ClientBuilder::class),
        $c->get(\PS\Webservice\Service\ElkService::class),
        $c->get(\PS\Webservice\Service\RedisQueue::class)
    );
});

$container->set(\PS\Webservice\Commands\ElasticSearch\IndexElk::class, function ($c) {
    return new \PS\Webservice\Commands\ElasticSearch\IndexElk(
        $c->get(\Elastic\Elasticsearch\ClientBuilder::class),
        $c->get(\PS\Webservice\Service\ElkService::class),
        $c->get(\PS\Webservice\Service\RedisQueue::class)
    );
});
$container->set(\PS\Webservice\Commands\WarmProductCacheCommand::class, function ($c) {
    return new \PS\Webservice\Commands\WarmProductCacheCommand(
        $c->get(\PS\Webservice\Service\PS\Product::class),
        $c->get(\PS\Webservice\Service\RedisQueue::class)
    );
});

$container->set(\PS\Webservice\Commands\ClearProductCacheCommand::class, function ($c) {
    return new \PS\Webservice\Commands\ClearProductCacheCommand(
        $c->get(\PS\Webservice\Service\PS\Product::class)
    );
});

$container->set(\PS\Webservice\Commands\RetryWithdrawalMailCommand::class, function ($c) {
    return new \PS\Webservice\Commands\RetryWithdrawalMailCommand($c->get(\PS\Webservice\Service\Withdrawal\WithdrawalService::class));
});
