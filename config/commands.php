<?php

/**
 * Registro dei comandi Symfony Console.
 * Inserire qui le FQCN (Fully Qualified Class Name) dei comandi CLI.
 */

return [
    \PS\Webservice\Commands\RetryWithdrawalMailCommand::class,
    \PS\Webservice\Commands\SyncInpostPointsCommand::class,
    \PS\Webservice\Commands\AddProductBundleCommand::class,
    \PS\Webservice\Commands\ClearProductCacheCommand::class,
    \PS\Webservice\Commands\WarmProductCacheCommand::class,
    \PS\Webservice\Commands\GenerateSitemap::class,
    \PS\Webservice\Commands\SendReviewRequestMailCommand::class,
    \PS\Webservice\Commands\SendOrderDelayMailCommand::class,
    \PS\Webservice\Commands\GiftCardMaintenanceCommand::class,
    \PS\Webservice\Commands\ResetCustomerPasswordCommand::class,
    \PS\Webservice\Commands\SendWeeklySellerFinancialSummaryCommand::class,
    \PS\Webservice\Commands\BackfillFinancialOrdersCommand::class,
    \PS\Webservice\Commands\RetrySellerSaleNotificationsCommand::class,
    \PS\Webservice\Commands\SendSellerSaleNotificationCommand::class,
    \PS\Webservice\Commands\RetryPendingStripeConnectTransfersCommand::class,
    \PS\Webservice\Commands\RetryQueuedStripeConnectTransferAllocationsCommand::class,
    \PS\Webservice\Commands\RecoverStripeConnectTransferAllocationCommand::class,
    \PS\Webservice\Commands\ManualStripeConnectSupplementCommand::class,
    \PS\Webservice\Commands\ManualStripeConnectInitialCommand::class,
    \PS\Webservice\Commands\RetryPendingStripeConnectRefundReversalsCommand::class,
    \PS\Webservice\Commands\ReconcileStripeFeesCommand::class,
    \PS\Webservice\Commands\BackfillStripeConnectPayoutsCommand::class,
    \PS\Webservice\Commands\ReconcileStripePayoutOrdersCommand::class,
    \PS\Webservice\Commands\ManualStripePayoutAttributionCommand::class,
    \PS\Webservice\Commands\ElasticSearch\CreateIndexElk::class,
    \PS\Webservice\Commands\ElasticSearch\AuditProductIndex::class,
    \PS\Webservice\Commands\ElasticSearch\IndexBulkProduct::class,
    \PS\Webservice\Commands\ElasticSearch\IndexProduct::class,
];
