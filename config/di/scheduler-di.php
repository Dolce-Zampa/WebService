<?php

// Definizioni di Dependency Injection per lo scheduler Symfony.

$container->set(\PS\Webservice\Commands\Scheduler\SendOrderDelayMailMessageHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\SendOrderDelayMailMessageHandler(
        $c->get(\PS\Webservice\Commands\SendOrderDelayMailCommand::class),
        filter_var(env('ORDER_DELAY_NOTIFICATIONS_ENABLED', false), FILTER_VALIDATE_BOOLEAN)
    );
});

$container->set(\PS\Webservice\Commands\Scheduler\SyncInpostPointsMessageHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\SyncInpostPointsMessageHandler(
        $c->get(\PS\Webservice\Service\PickupPoints\InpostCatalog::class),
        filter_var(env('INPOST_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN)
    );
});

$container->set(\PS\Webservice\Commands\Scheduler\AppScheduleProvider::class, function () {
    return new \PS\Webservice\Commands\Scheduler\AppScheduleProvider();
});

$container->set(\PS\Webservice\Commands\Scheduler\ReconcileProductIndexMessageHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\ReconcileProductIndexMessageHandler(
        new \PS\Webservice\Service\ProductIndexReconciler(
            new \PS\Webservice\Service\ProductIndexAudit($c->get(\Elastic\Elasticsearch\ClientBuilder::class)),
            $c->get(\PS\Webservice\Service\RedisQueue::class)
        )
    );
});

$container->set(\PS\Webservice\Commands\Scheduler\ScheduledPromotionCacheMessageHandler::class, function () {
    return new \PS\Webservice\Commands\Scheduler\ScheduledPromotionCacheMessageHandler(
        new \GuzzleHttp\Client(), (string) env('PS_BASE_URL', ''), (string) env('WEBSERVICE_KEY', '')
    );
});

$container->set(\PS\Webservice\Commands\Scheduler\GiftCardMaintenanceMessageHandler::class, function () {
    $key = (string) env('GIFT_CARD_MAINTENANCE_KEY', '');
    return new \PS\Webservice\Commands\Scheduler\GiftCardMaintenanceMessageHandler(
        new \GuzzleHttp\Client(), (string) env('GIFT_CARD_API_URL', ''),
        $key !== '' ? $key : (string) env('GIFT_CARD_API_KEY', ''),
        \PS\Webservice\Service\GiftCard\GiftCardClient::verifyTlsForEnvironment(
            (string) env('APP_ENV', 'production'), env('GIFT_CARD_ALLOW_INSECURE_TLS', false)
        )
    );
});

$container->set(\PS\Webservice\Commands\Scheduler\RecoverGiftCardCheckoutsMessageHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\RecoverGiftCardCheckoutsMessageHandler($c);
});

$container->set(\PS\Webservice\Commands\Scheduler\SendReviewRequestMailMessageHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\SendReviewRequestMailMessageHandler(
        $c->get(\PS\Webservice\Commands\SendReviewRequestMailCommand::class)
    );
});
$container->set(\PS\Webservice\Commands\Scheduler\GenerateSitemapHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\GenerateSitemapHandler(
        $c->get(\PS\Webservice\Commands\GenerateSitemap::class)
    );
});

$container->set(\PS\Webservice\Commands\Scheduler\SendWeeklySellerFinancialSummaryMessageHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\SendWeeklySellerFinancialSummaryMessageHandler(
        $c->get(\PS\Webservice\Commands\SendWeeklySellerFinancialSummaryCommand::class)
    );
});

$container->set(\PS\Webservice\Commands\Scheduler\RetryPendingStripeConnectTransfersMessageHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\RetryPendingStripeConnectTransfersMessageHandler(
        $c->get(\PS\Webservice\Commands\RetryPendingStripeConnectTransfersCommand::class)
    );
});

$container->set(\PS\Webservice\Commands\Scheduler\RetryQueuedStripeConnectTransferAllocationsMessageHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\RetryQueuedStripeConnectTransferAllocationsMessageHandler(
        $c->get(\PS\Webservice\Commands\RetryQueuedStripeConnectTransferAllocationsCommand::class)
    );
});

$container->set(\PS\Webservice\Commands\Scheduler\RetryWithdrawalMailMessageHandler::class, function ($c) {
    return new \PS\Webservice\Commands\Scheduler\RetryWithdrawalMailMessageHandler($c->get(\PS\Webservice\Service\Withdrawal\WithdrawalService::class));
});
