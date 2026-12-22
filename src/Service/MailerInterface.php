<?php

namespace PS\Webservice\Service;

use PS\Webservice\Domain\Financial\WeeklySellerFinancialSummary;

interface MailerInterface
{
    public function sendSignUpMail(string $email, string $username): void;

    public function sendResetPasswordMail(string $email, string $token): void;

    public function sendResetPasswordConfirmationMail(string $email): void;

    public function sendPremiumSignUpMail(string $email, string $username): void;

    public function sendRecoveryCartExpired(string $email, string $paymentUrl, array $products, string $cartTotal, $firstname = '');

    public function sendReviewRequestMail(string $email, string $firstname, int $idOrder): void;

    /** @param list<string> $products */
    public function sendOrderDelayMail(string $email, string $firstname, string $orderReference, array $products): void;

    public function sendWeeklySellerFinancialSummary(string $email, string $sellerName, WeeklySellerFinancialSummary $summary): void;

    /** @param array<int, array{name: string, quantity: int, amount: string, details?: array<int, string>}> $items */
    public function sendSellerSaleNotification(string $email, string $sellerName, string $orderReference, string $finalizedAt, array $items, string $amount, string $status): void;

    /** @param array<string, string> $instructions */
    public function sendStripeBankTransferInstructions(string $email, string $firstname, array $instructions): void;
}
