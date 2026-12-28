<?php
declare(strict_types=1);

namespace PS\Webservice\Service\PS;

use Illuminate\Support\Facades\Log;
use PS\Webservice\Domain\Entities\ManufactureEntity;
use PS\Webservice\Domain\Enums\TemplateMail;
use PS\Webservice\Domain\Financial\WeeklySellerFinancialSummary;
use PS\Webservice\Domain\Object\OrderSession;
use PS\Webservice\Domain\Object\PayloadServiceData;
use PS\Webservice\Facades\PaymentService;
use PS\Webservice\Service\MailerInterface;
use PS\Webservice\Traits\UseCache;

class Mailer extends PrestashopService implements PrestashopServiceInterface, MailerInterface {
    use UseCache;

    /** The receipt contains the immutable declaration, not just a link to a mutable webpage. */
    public function sendWithdrawalMail(string $email, string $kind, array $payload): void
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($kind === 'guest_link') {
            $template = 'withdrawal_link';
            $subject = 'Accedi alla funzione di recesso online';
            $variables = ['url' => $escape($payload['url'])];
        } else {
            $template = 'withdrawal_receipt';
            $subject = $kind === 'receipt' ? 'Ricevuta della dichiarazione di recesso' : 'Nuova dichiarazione di recesso da gestire';
            $text = $payload['declaration'] . "\nID: " . $payload['id'] . "\nOrdine: " . $payload['order_reference'] .
                " (" . $payload['order_id'] . ")\nNome: " . $payload['name'] . "\nEmail: " . $payload['email'] .
                "\nTrasmissione (UTC): " . $payload['submitted_at'] . "\nBeni interessati:\n";
            foreach ($payload['items'] as $item) {
                $text .= '- ' . $item['name'] . ' × ' . $item['quantity'] . ' (riga ' . $item['order_detail_id'] . ', venditore: ' . $item['seller_name'] . ")\n";
            }
            $text .= "\n" . $payload['instructions'];
            $variables = ['declaration_html' => nl2br($escape($text)), 'declaration_text' => $text];
        }
        $this->httpService->setUrl('/mailer?debug=true');
        $result = $this->httpService->invoke('POST', new PayloadServiceData([
            'subject' => $subject, 'to_email' => $email, 'template' => $template, 'template_vars' => $variables,
        ]));
        if ($result->failed() || ($result->toArray()['success'] ?? false) !== true) {
            throw new \RuntimeException('Withdrawal email delivery was not confirmed.');
        }
    }

    public function sendRegistrationVerificationMail(string $email, string $token): void
    {
        $url = rtrim((string) env('APP_URL'), '/') . '/register#token=' . rawurlencode($token);
        $this->httpService->setUrl('/mailer?debug=true');
        $result = $this->httpService->invoke('POST', new PayloadServiceData([
            'subject' => 'Conferma la tua email per registrarti',
            'to_email' => $email,
            'template' => 'registration_verification',
            'template_vars' => ['url' => $url],
        ]));
        if ($result->failed() || ($result->toArray()['success'] ?? false) !== true) {
            throw new \RuntimeException('Unable to send registration verification email');
        }
    }

    public function sendSignUpMail($email, $username):void 
    {
        //generate a token for the user and save into a cache
        $token = bin2hex(random_bytes(16));

        $this->tags(['user-signup']);
        $this->setToCache($token, $email, 3600); // Cache for 1 hour

        try {
            $this->httpService->setUrl('/mailer?debug=true');
            $this->httpService->invoke('POST',
            new PayloadServiceData(
                [
                    'subject' => 'Benvenuto su Dolce & Zampa!',
                    'to_email' => $email,
                    'to_name' => $username,
                    'template_vars' => [
                        'email' => $email,
                        'token' => $token,
                        'firstname' => $username,
                        'lastname' => '',
                    ],
                    'template' => TemplateMail::SIGNUP->value
                ]
            ));
        } catch (\Throwable $e) {
           throw new PrestashopConnectorException($this->httpService, $e);
        }
        
    }

    public function sendSignupSellerMail(string $email, string $username): void
    {
        try {
            $this->httpService->setUrl('/mailer?debug=true');
            $this->httpService->invoke('POST',
                new PayloadServiceData(
                    [
                        'subject' => 'Benvenuto su Dolce & Zampa come artigiano!',
                        'to_email' => $email,
                        'to_name' => $username,
                        'template' => TemplateMail::SIGNUP_SELLER->value,
                    ]
                ));
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }

    public function sendResetPasswordMail(string $email, string $token): void
    {
        try {
            $this->httpService->setUrl('/mailer?debug=true');
            $this->httpService->invoke('POST',
                new PayloadServiceData(
                    [
                        'subject' => 'Link reset password acocunt',
                        'to_email' => $email,
                        'template' => TemplateMail::RESET_PASSWORD->value,
                        'template_vars' => [
                            'token' => $token,
                            'url' => env('APP_URL') . '/reset-password?token=' . $token
                        ]
                    ]
                ));
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }

    public function sendResetPasswordConfirmationMail(string $email): void
    {
        try {
            $this->httpService->setUrl('/mailer?debug=true');
            $this->httpService->invoke('POST',
                new PayloadServiceData(
                    [
                        'subject' => 'Password reset successfully',
                        'to_email' => $email,
                        'template' => TemplateMail::PASSWORD_UPDATED->value,
                    ]
                ));
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }

    public function sendPremiumSignUpMail(string $email, string $username): void
    {
        try {
            $orderSession = OrderSession::create([
                'line_items' => [
                    ['price' => env('STRIPE_PREMIUM_PRICE_ID'), 'quantity' => 1],
                ]
            ], $this);
            $paymentLink = PaymentService::getPaymentUrl(
                $orderSession,
                ManufactureEntity::create([
                    'username' => $username,
                    'email' => $email,
                    'product' => 'premium'
                ], new PrestashopService($this->httpService))
            );
        } catch (\Throwable $e) {
            Log::critical("Failed to generate payment link for premium signup: " . $e->getMessage());
            throw new PrestashopConnectorException($this->httpService, $e);
        }

        try {
            $this->httpService->setUrl('/mailer?debug=true');
            $this->httpService->invoke('POST',
                new PayloadServiceData(
                    [
                        'subject' => 'Benvenuto nel programma Premium di Dolce & Zampa!',
                        'to_email' => $email,
                        'to_name' => $username,
                        'template' => TemplateMail::PREMIUM_SIGNUP->value,
                        'template_vars' => [
                            'name' => $username,
                            'payment_url' => $paymentLink,
                        ]
                    ]
                ));
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }



    public function sendRecoveryCartExpired(string $email, string $paymentUrl, array $products, string $cartTotal, $firstname = '')
    {
         try {
            $this->httpService->setUrl('/mailer?debug=true');
            $this->httpService->invoke('POST',
                new PayloadServiceData(
                    [
                        'subject' => 'Sei ancora in tempo per il tuo ordine!',
                        'to_email' => $email,
                        'template' => TemplateMail::ABBANDONED_CART->value,
                        'template_vars' => [
                            'products_list' => $this->recoveryCartHtml($products, $cartTotal),
                            'cart_total' => $cartTotal,
                            'recovery_url' => $paymentUrl,
                            'firstname' => $firstname,
                        ]
                    ]
                ));
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }

    public function sendSubscriptionConfirmation(string $email)
    {
        try {
            $this->httpService->setUrl('/mailer?debug=true');
            $this->httpService->invoke('POST',
                new PayloadServiceData(
                    [
                        'subject' => 'Conferma iscrizione',
                        'to_email' => $email,
                        'template' => TemplateMail::SUBSCRIPTION_CONFIRMATION->value,
                        'template_vars' => [
                            'email' => $email,
                        ]
                    ]
                ));
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }

    public function sendReviewRequestMail(string $email, string $firstname, int $idOrder): void
    {
        $reviewUrl = trim((string) env('TRUSTPILOT_REVIEW_URL', ''));
        $reviewHost = strtolower((string) parse_url($reviewUrl, PHP_URL_HOST));

        if (
            filter_var($reviewUrl, FILTER_VALIDATE_URL) === false
            || ($reviewHost !== 'trustpilot.com' && !str_ends_with($reviewHost, '.trustpilot.com'))
        ) {
            throw new \LogicException('TRUSTPILOT_REVIEW_URL must be a valid Trustpilot URL before review emails can be sent.');
        }

        try {
            $this->httpService->setUrl('/mailer?debug=true');
            $this->httpService->invoke('POST',
                new PayloadServiceData(
                    [
                        'subject' => 'Racconta la tua esperienza con Dolce & Zampa',
                        'to_email' => $email,
                        'to_name' => $firstname,
                        'template' => TemplateMail::REVIEW_REQUEST->value,
                        'template_vars' => [
                            'firstname' => $firstname,
                            'id_order' => $idOrder,
                            'review_url' => $reviewUrl,
                        ]
                    ]
                ));
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }

    public function sendOrderDelayMail(string $email, string $firstname, string $orderReference, array $products): void
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->httpService->setUrl('/mailer?debug=true');
        $result = $this->httpService->invoke('POST', new PayloadServiceData([
            'subject' => 'Un aggiornamento sui tempi del tuo ordine Dolce & Zampa',
            'to_email' => $email,
            'to_name' => $firstname,
            'template' => TemplateMail::ORDER_DELAY->value,
            'template_vars' => [
                'firstname' => $firstname,
                'firstname_html' => $escape($firstname),
                'order_reference' => $orderReference,
                'order_reference_html' => $escape($orderReference),
                'delayed_products_html' => '<ul><li>' . implode('</li><li>', array_map($escape, $products)) . '</li></ul>',
                'delayed_products_text' => implode("\n", array_map(static fn (string $name): string => '- ' . $name, $products)),
            ],
        ]));

        if ($result->failed() || ($result->toArray()['success'] ?? false) !== true) {
            throw new \RuntimeException('Unable to send order delay notice.');
        }
    }

    public function sendWeeklySellerFinancialSummary(string $email, string $sellerName, WeeklySellerFinancialSummary $summary): void
    {
        try {
            $this->httpService->setUrl('/mailer?debug=true');
            $this->httpService->invoke('POST', new PayloadServiceData([
                'subject' => 'Il tuo riepilogo finanziario settimanale',
                'to_email' => $email,
                'to_name' => $sellerName,
                'template' => TemplateMail::WEEKLY_SELLER_FINANCIAL_SUMMARY->value,
                'template_vars' => [
                    'seller_name' => $sellerName,
                    'period_start' => $summary->period->startsAt->format('d/m/Y'),
                    'period_end' => $summary->period->endsAt->modify('-1 day')->format('d/m/Y'),
                    'timezone' => $summary->period->timezone->getName(),
                    'summary_rows' => $this->weeklyFinancialSummaryRows($summary),
                    'has_activity' => $summary->hasActivity() ? '1' : '0',
                ],
            ]));
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }

    public function sendSellerSaleNotification(string $email, string $sellerName, string $orderReference, string $finalizedAt, array $items, string $amount, string $status): void
    {
        try {
            $this->httpService->setUrl('/mailer?debug=true');
            $response = $this->httpService->invoke('POST', new PayloadServiceData([
                'subject' => 'Hai ricevuto una nuova vendita',
                'to_email' => $email,
                'to_name' => $sellerName,
                'template' => TemplateMail::SELLER_SALE->value,
                'template_vars' => [
                    'seller_name' => $sellerName,
                    'order_reference' => $orderReference,
                    'finalized_at' => $finalizedAt,
                    'items_html' => $this->sellerSaleItemsHtml($items),
                    'items_text' => $this->sellerSaleItemsText($items),
                    'amount' => $amount,
                    'status' => $status,
                ],
            ]));
            if ($response->failed()) {
                throw new \RuntimeException('PrestaShop rejected seller sale notification with HTTP ' . $response->getHttpCode() . '.');
            }

            $payload = $response->toArray();
            if (($payload['success'] ?? false) !== true) {
                throw new \RuntimeException('PrestaShop did not confirm seller sale notification delivery.');
            }
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }

    public function sendStripeBankTransferInstructions(string $email, string $firstname, array $instructions): void
    {
        try {
            $templateVars = ['firstname' => $firstname] + $instructions;
            foreach ($templateVars as $key => $value) {
                $templateVars[$key . '_html'] = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            $this->httpService->setUrl('/mailer?debug=true');
            $response = $this->httpService->invoke('POST', new PayloadServiceData([
                'subject' => 'Istruzioni per il bonifico del tuo ordine',
                'to_email' => $email,
                'to_name' => $firstname,
                'template' => TemplateMail::STRIPE_BANK_TRANSFER->value,
                'template_vars' => $templateVars,
            ]));
            if ($response->failed() || ($response->toArray()['success'] ?? false) !== true) {
                throw new \RuntimeException('PrestaShop did not confirm bank transfer email delivery.');
            }
        } catch (\Throwable $e) {
            throw new PrestashopConnectorException($this->httpService, $e);
        }
    }

    private function weeklyFinancialSummaryRows(WeeklySellerFinancialSummary $summary): string
    {
        if ($summary->currencies === []) {
            return '<tr><td colspan="2" style="padding:12px">Nessuna attività finanziaria nel periodo.</td></tr>';
        }

        $rows = '';
        foreach ($summary->currencies as $currency) {
            $unit = htmlspecialchars($currency->currency, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $amount = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' ' . $unit;
            $rows .= '<tr><td colspan="2" style="padding:14px 12px 6px;font-weight:bold;background:#F3EBDD">' . $unit . '</td></tr>'
                . '<tr><td style="padding:8px 12px">Vendite finalizzate</td><td align="right" style="padding:8px 12px">' . $currency->completedSales . ' · ' . $amount($currency->grossSales) . '</td></tr>'
                . '<tr><td style="padding:8px 12px">Commissioni</td><td align="right" style="padding:8px 12px">' . $amount($currency->commissions) . '</td></tr>'
                . '<tr><td style="padding:8px 12px;font-weight:bold">La tua spettanza</td><td align="right" style="padding:8px 12px;font-weight:bold">' . $amount($currency->sellerDue) . '</td></tr>'
                . '<tr><td style="padding:8px 12px">Trasferimenti al conto Stripe</td><td align="right" style="padding:8px 12px">' . $currency->completedTransfers . ' · ' . $amount($currency->completedTransferAmount) . '</td></tr>'
                . '<tr><td style="padding:8px 12px">Payout completati</td><td align="right" style="padding:8px 12px">' . $currency->completedPayouts . ' · ' . $amount($currency->completedPayoutAmount) . '</td></tr>'
                . '<tr><td style="padding:8px 12px">Payout in attesa</td><td align="right" style="padding:8px 12px">' . $currency->pendingPayouts . ' · ' . $amount($currency->pendingPayoutAmount) . '</td></tr>'
                . '<tr><td style="padding:8px 12px">Rimborsi</td><td align="right" style="padding:8px 12px">' . $amount($currency->refunds) . '</td></tr>';
        }

        return $rows;
    }

    /** @param array<int, array{name?: mixed, quantity?: mixed, amount?: mixed, details?: array<int, mixed>}> $items */
    private function sellerSaleItemsHtml(array $items): string
    {
        if ($items === []) {
            return '<tr><td colspan="3" style="padding:14px 16px;color:#727272">Nessun prodotto disponibile.</td></tr>';
        }

        $rows = '';
        foreach ($items as $item) {
            $name = htmlspecialchars((string) ($item['name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $amount = htmlspecialchars((string) ($item['amount'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $details = $this->sellerSaleItemDetails($item);
            $rows .= '<tr>'
                . '<td style="padding:14px 16px;border-top:1px solid #E9E4DC;font-size:14px;color:#41403E">' . $name . $details . '</td>'
                . '<td align="right" style="padding:14px 16px;border-top:1px solid #E9E4DC;font-size:14px;color:#41403E">' . $quantity . '</td>'
                . '<td align="right" style="padding:14px 16px;border-top:1px solid #E9E4DC;font-size:14px;color:#41403E">' . $amount . '</td>'
                . '</tr>';
        }

        return $rows;
    }

    /** @param array<int, array{name?: mixed, quantity?: mixed, amount?: mixed, details?: array<int, mixed>}> $items */
    private function sellerSaleItemsText(array $items): string
    {
        if ($items === []) {
            return 'Nessun prodotto disponibile.';
        }

        $lines = [];
        foreach ($items as $item) {
            $name = trim((string) ($item['name'] ?? 'Prodotto'));
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $amount = trim((string) ($item['amount'] ?? ''));
            $details = $this->sellerSaleItemDetails($item, false);
            $lines[] = sprintf('- %s%s × %d: %s', $name, $details, $quantity, $amount);
        }

        return implode("\n", $lines);
    }

    /** @param array{details?: array<int, mixed>} $item */
    private function sellerSaleItemDetails(array $item, bool $html = true): string
    {
        $details = $item['details'] ?? [];
        if (!is_array($details)) {
            return '';
        }
        $details = array_values(array_filter(array_map(static fn (mixed $detail): string => trim((string) $detail), $details)));
        if ($details === []) {
            return '';
        }

        if (!$html) {
            return ' (' . implode('; ', $details) . ')';
        }

        return '<br><span style="display:inline-block;margin-top:4px;font-size:12px;line-height:1.5;color:#727272">'
            . implode('<br>', array_map(static fn (string $detail): string => htmlspecialchars($detail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $details))
            . '</span>';
    }

    private function recoveryCartHtml(array $products, string $cartTotal): string
    {
        $productsHtml = '';
        $subtotalCents = 0;

        foreach ($products as $product) {
            $priceData = $product['price_data'] ?? [];
            $productData = $priceData['product_data'] ?? [];
            $image = $productData['images'][0] ?? '';
            $name = $productData['name'] ?? '';

            $quantity = max(1, (int) ($product['quantity'] ?? 1));
            $lineCents = (int) ($priceData['unit_amount'] ?? 0) * $quantity;
            $subtotalCents += $lineCents;
            $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeImage = htmlspecialchars($image, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $thumbnail = $safeImage === ''
                ? ''
                : '<img src="' . $safeImage . '"
                    width="64" height="64"
                    style="display:block;width:64px;height:64px;object-fit:cover;border-radius:8px;"
                    alt="' . $safeName . '">';

            $productsHtml .= '
                <table width="100%" cellpadding="0" cellspacing="0" border="0"
                    role="presentation" style="border-bottom:1px solid #E9E4DC;">
                    <tr>

                        <td valign="middle" style="padding:16px 0; width:72px;">
                            ' . $thumbnail . '
                        </td>

                        <td valign="middle"
                            style="padding:16px 12px;font-family:Arial,Helvetica,sans-serif;">

                            <div style="font-size:14px;line-height:20px;font-weight:600;color:#252525;">
                                ' . $safeName . ($quantity > 1 ? ' × ' . $quantity : '') . '
                            </div>

                        </td>

                        <td
                            valign="middle"
                            align="right"
                            style="padding:16px 0;font-family:Arial,Helvetica,sans-serif;font-size:14px;font-weight:600;color:#252525;white-space:nowrap;">

                            €' . number_format($lineCents / 100, 2, ',', '.') . '

                        </td>

                    </tr>
                </table>';
        }

        if (is_numeric($cartTotal)) {
            $discountCents = $subtotalCents - (int) round((float) $cartTotal * 100);
            if ($discountCents > 0) {
                $productsHtml .= '<table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation">'
                    . '<tr><td style="padding:16px 0;font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#252525">Sconto applicato</td>'
                    . '<td align="right" style="padding:16px 0;font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#252525">-€'
                    . number_format($discountCents / 100, 2, ',', '.') . '</td></tr></table>';
            }
        }

        return $productsHtml;
    }
   
}
