<?php

declare(strict_types=1);

namespace PS\Webservice\Service\Withdrawal;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;

/** Records a declaration before attempting delivery; never approves refunds or rejects uncertain legal eligibility. */
final class WithdrawalService
{
    public const INSTRUCTIONS = 'La dichiarazione è stata trasmessa. Conserva questa ricevuta. Contatta l’assistenza tramite i recapiti del sito per concordare con il venditore l’indirizzo e le modalità di restituzione; non spedire a indirizzi non confermati. Non occorre attendere un’approvazione per esercitare il recesso. Restano disponibili gli altri mezzi previsti dalla legge. La verifica di termini ed eventuali eccezioni è distinta dalla registrazione della dichiarazione.';

    /** @param \Closure(string,string,array):void $sendMail */
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WithdrawalCipher $cipher,
        private readonly \Closure $sendMail,
        private readonly string $siteUrl,
        private readonly string $supportEmail,
    ) {}

    public function customerOrder(int $orderId, string $sub): object
    {
        $customer = $this->db->table('customer')->where('sub', $sub)->value('id_customer');
        $order = $customer ? $this->db->table('orders')->where('id_order', $orderId)->where('id_customer', $customer)->first() : null;
        if (!$order) throw new WithdrawalException('Ordine non trovato.', 404);
        return $order;
    }

    public function guestOrder(string $token): object
    {
        $record = preg_match('/\A[a-f0-9]{64}\z/', $token)
            ? $this->db->table('dz_withdrawal_tokens')->where('token_hash', hash('sha256', $token))->where('expires_at', '>', $this->now())->first() : null;
        $order = $record ? $this->db->table('orders')->where('id_order', $record->order_id)->first() : null;
        if (!$order) throw new WithdrawalException('Collegamento non valido o scaduto. Richiedi un nuovo collegamento.', 404);
        return $order;
    }

    /** A generic response is returned even for unknown orders or a rate limit; delivery happens asynchronously. */
    public function requestGuestLink(string $reference, string $email, string $ip): void
    {
        $reference = trim($reference);
        $email = strtolower(trim($email));
        if (strlen($reference) > 64 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) return;
        $this->db->transaction(function () use ($reference, $email, $ip): void {
            if (!$this->rateLimit('ip:' . $ip, 20) || !$this->rateLimit('target:' . $reference . ':' . $email, 5)) return;
            $orders = $this->db->table('orders as o')->join('customer as c', 'c.id_customer', '=', 'o.id_customer')
                ->where('o.reference', $reference)->whereRaw('LOWER(c.email) = ?', [$email])->select('o.*')->limit(20)->get();
            // A reference can span several PrestaShop orders. Each contract gets its own verified link.
            foreach ($orders as $order) {
                $token = bin2hex(random_bytes(32));
                $this->db->table('dz_withdrawal_tokens')->insert([
                    'token_hash' => hash('sha256', $token), 'order_id' => $order->id_order,
                    'created_at' => $this->now(), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
                ]);
                $this->queue(null, 'guest_link', $email, ['url' => rtrim($this->siteUrl, '/') . '/recesso#token=' . $token], $token);
            }
        });
    }

    private function rateLimit(string $key, int $limit): bool
    {
        $bucket = gmdate('Y-m-d H:00:00');
        $query = fn () => $this->db->table('dz_withdrawal_rate_limits')->where('bucket_key', hash('sha256', $key))->where('bucket_at', $bucket);
        $this->db->table('dz_withdrawal_rate_limits')->insertOrIgnore(['bucket_key' => hash('sha256', $key), 'bucket_at' => $bucket, 'attempts' => 0]);
        $row = $query()->lockForUpdate()->first();
        if ((int) $row->attempts >= $limit) return false;
        $query()->increment('attempts');
        return true;
    }

    public function orderView(object $order): array
    {
        $customer = $this->db->table('customer')->where('id_customer', $order->id_customer)->first();
        if (!$customer) throw new WithdrawalException('Ordine non trovato.', 404);
        $withdrawals = [];
        foreach ($this->db->table('dz_withdrawals')->where('order_id', $order->id_order)->orderBy('submitted_at')->get() as $row) {
            $withdrawals[] = $this->serialize($row);
        }
        return ['order' => [
            'id' => (int) $order->id_order, 'reference' => (string) $order->reference,
            'name' => trim((string) $customer->firstname . ' ' . (string) $customer->lastname),
            'email' => (string) $customer->email, 'items' => $this->orderItems($order),
        ], 'withdrawals' => $withdrawals];
    }

    private function orderItems(object $order): array
    {
        $rows = $this->db->table('order_detail as d')->leftJoin('product as p', 'p.id_product', '=', 'd.product_id')
            ->leftJoin('manufacturer as s', 's.id_manufacturer', '=', 'p.id_manufacturer')
            ->where('d.id_order', $order->id_order)->orderBy('d.id_order_detail')
            ->get(['d.id_order_detail', 'd.product_name', 'd.product_quantity', 's.id_manufacturer as seller_id', 's.name as seller_name']);
        $snapshots = [];
        if ($this->db->getSchemaBuilder()->hasTable('financial_commission_snapshots')) {
            foreach ($this->db->table('financial_commission_snapshots')->where('order_id', $order->id_order)->get(['order_item_id', 'artisan_id']) as $snapshot) {
                $snapshots[(int) $snapshot->order_item_id] = (int) $snapshot->artisan_id;
            }
        }
        $items = [];
        foreach ($rows as $row) {
            $snapshotSellerId = $snapshots[(int) $row->id_order_detail] ?? null;
            $candidateSellerId = $row->seller_id ? (int) $row->seller_id : null;
            if ($snapshotSellerId === null) {
                // Current catalogue ownership is only a hint for legacy orders, never a grant to customer data.
                $row->seller_id = null;
                $row->seller_name = null;
            }
            if ($snapshotSellerId !== null) {
                $seller = $this->db->table('manufacturer')->where('id_manufacturer', $snapshotSellerId)->first();
                $row->seller_id = $snapshotSellerId;
                $row->seller_name = $seller->name ?? null;
            }
            $already = (int) $this->db->table('dz_withdrawal_items')->where('order_detail_id', $row->id_order_detail)->sum('quantity');
            $items[] = [
                'order_detail_id' => (int) $row->id_order_detail, 'name' => (string) $row->product_name,
                'quantity' => max(0, (int) $row->product_quantity - $already),
                'ordered_quantity' => (int) $row->product_quantity,
                'seller_id' => $row->seller_id ? (int) $row->seller_id : null,
                'seller_name' => $row->seller_name ?: 'Venditore da verificare con assistenza',
                'personalization' => 'unknown', 'delivery_date' => null,
                'seller_source' => $snapshotSellerId !== null ? 'order_snapshot' : 'requires_review',
                'candidate_seller_id' => $snapshotSellerId === null ? $candidateSellerId : null,
            ];
        }
        return $items;
    }

    public function submit(object $authorizedOrder, array $body): array
    {
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        $email = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
        $key = is_string($body['idempotency_key'] ?? null) ? $body['idempotency_key'] : '';
        if ($name === '' || mb_strlen($name) > 180 || preg_match('/[\r\n]/', $name)
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254
            || !preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $key)) {
            throw new WithdrawalException('Conferma nome, email e identificativo della richiesta.', 422);
        }
        $selection = [];
        if (!is_array($body['items'] ?? null) || count($body['items']) > 200) throw new WithdrawalException('Seleziona almeno un bene.', 422);
        foreach ($body['items'] as $item) {
            if (!is_array($item) || !is_int($item['order_detail_id'] ?? null) || $item['order_detail_id'] < 1
                || !is_int($item['quantity'] ?? null) || $item['quantity'] < 1 || isset($selection[$item['order_detail_id']])) {
                throw new WithdrawalException('Beni o quantità non validi.', 422);
            }
            $selection[$item['order_detail_id']] = $item['quantity'];
        }
        if ($selection === []) throw new WithdrawalException('Seleziona almeno un bene.', 422);
        ksort($selection);
        $hash = hash('sha256', json_encode([$name, $email, $selection], JSON_THROW_ON_ERROR));
        $result = $this->db->transaction(function () use ($authorizedOrder, $name, $email, $key, $selection, $hash): array {
            // All declarations for an order serialize here, including different idempotency keys.
            $order = $this->db->table('orders')->where('id_order', $authorizedOrder->id_order)->lockForUpdate()->first();
            if (!$order) throw new WithdrawalException('Ordine non trovato.', 404);
            $existing = $this->db->table('dz_withdrawals')->where('order_id', $order->id_order)->where('idempotency_key', hash('sha256', $key))->first();
            if ($existing) {
                if (!hash_equals((string) $existing->payload_hash, $hash)) throw new WithdrawalException('Identificativo già usato per una dichiarazione diversa.', 409);
                return ['id' => (string) $existing->id, 'created' => false];
            }
            $storedEmail = strtolower(trim((string) $this->db->table('customer')->where('id_customer', $order->id_customer)->value('email')));
            if ($email !== $storedEmail) throw new WithdrawalException('Usa il recapito verificato dell’ordine. Per cambiarlo contatta l’assistenza.', 422);
            $available = array_column($this->orderItems($order), null, 'order_detail_id');
            $items = [];
            foreach ($selection as $lineId => $quantity) {
                if (!isset($available[$lineId]) || $quantity > $available[$lineId]['quantity']) throw new WithdrawalException('Quantità non disponibile o già inclusa in una dichiarazione.', 422);
                $items[] = [...$available[$lineId], 'quantity' => $quantity];
            }
            $id = bin2hex(random_bytes(16));
            $now = $this->now();
            $payload = ['id' => $id, 'order_id' => (int) $order->id_order, 'order_reference' => (string) $order->reference,
                'name' => $name, 'email' => $email, 'submitted_at' => $this->iso($now), 'items' => $items,
                'declaration' => 'Comunico di recedere dal contratto relativo ai beni e alle quantità indicati in questa dichiarazione.',
                'instructions' => self::INSTRUCTIONS];
            $this->db->table('dz_withdrawals')->insert(['id' => $id, 'order_id' => $order->id_order,
                'idempotency_key' => hash('sha256', $key), 'payload_hash' => $hash, 'payload_ciphertext' => $this->cipher->seal($payload),
                'status' => 'received', 'submitted_at' => $now, 'updated_at' => $now]);
            $this->queue($id, 'receipt', $email, $payload, 'consumer');
            $sellers = [];
            foreach ($items as $item) {
                $this->db->table('dz_withdrawal_items')->insert(['withdrawal_id' => $id, 'order_detail_id' => $item['order_detail_id'],
                    'quantity' => $item['quantity'], 'seller_id' => $item['seller_id']]);
                if ($item['seller_id']) $sellers[$item['seller_id']] = true;
            }
            foreach (array_keys($sellers) as $sellerId) {
                $this->db->table('dz_withdrawal_sellers')->insert(['withdrawal_id' => $id, 'seller_id' => $sellerId, 'status' => 'received', 'updated_at' => $now]);
                $sellerPayload = $payload;
                $sellerPayload['items'] = array_values(array_filter($items, static fn (array $item): bool => $item['seller_id'] === $sellerId));
                $sellerEmail = (string) $this->db->table('manufacturer')->where('id_manufacturer', $sellerId)->value('email');
                // Missing seller contacts are visible in the support queue, never a reason to reject the declaration.
                if (filter_var($sellerEmail, FILTER_VALIDATE_EMAIL)) $this->queue($id, 'seller', $sellerEmail, $sellerPayload, (string) $sellerId);
                $this->event($id, $sellerId, 'received', ['status' => 'received']);
            }
            if (filter_var($this->supportEmail, FILTER_VALIDATE_EMAIL)) $this->queue($id, 'support', $this->supportEmail, $payload, 'support');
            $this->event($id, null, 'received', ['status' => 'received']);
            return ['id' => $id, 'created' => true];
        });
        // Mail cannot undo the declaration; pending status survives process failure.
        $this->deliverPending(1, $result['id'], 'receipt');
        $row = $this->db->table('dz_withdrawals')->where('id', $result['id'])->first();
        return ['withdrawal' => $this->serialize($row), 'created' => $result['created']];
    }

    private function queue(?string $id, string $kind, string $email, array $payload, string $key): void
    {
        $now = $this->now();
        $this->db->table('dz_withdrawal_deliveries')->insertOrIgnore([
            'withdrawal_id' => $id, 'delivery_key' => hash('sha256', ($id ?? 'guest') . ':' . $kind . ':' . $key), 'kind' => $kind,
            'payload_ciphertext' => $this->cipher->seal(['email' => $email, 'content' => $payload]), 'status' => 'pending', 'attempts' => 0,
            'available_at' => $now, 'lease_until' => null, 'last_error' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** Atomic claim plus a lease recovers crashes; a transport timeout can produce a duplicate receipt, never a duplicate declaration. */
    public function deliverPending(int $limit = 100, ?string $withdrawalId = null, ?string $kind = null): void
    {
        $now = $this->now();
        $query = $this->db->table('dz_withdrawal_deliveries')->where('status', '!=', 'sent')->where('available_at', '<=', $now)
            ->where(function ($q) use ($now): void { $q->whereNull('lease_until')->orWhere('lease_until', '<=', $now); });
        if ($withdrawalId !== null) $query->where('withdrawal_id', $withdrawalId);
        if ($kind !== null) $query->where('kind', $kind);
        foreach ($query->orderBy('id')->limit(max(1, min(500, $limit)))->get() as $delivery) {
            $claimed = $this->db->table('dz_withdrawal_deliveries')->where('id', $delivery->id)->where('status', '!=', 'sent')->where('available_at', '<=', $now)
                ->where(function ($q) use ($now): void { $q->whereNull('lease_until')->orWhere('lease_until', '<=', $now); })
                ->update(['status' => 'sending', 'lease_until' => gmdate('Y-m-d H:i:s', time() + 300),
                    'attempts' => (int) $delivery->attempts + 1, 'updated_at' => $now]);
            if (!$claimed) continue;
            try {
                $payload = $this->cipher->open((string) $delivery->payload_ciphertext);
                ($this->sendMail)((string) $payload['email'], (string) $delivery->kind, $payload['content']);
                $this->db->table('dz_withdrawal_deliveries')->where('id', $delivery->id)->update([
                    'status' => 'sent', 'lease_until' => null, 'last_error' => null, 'updated_at' => $this->now(),
                ]);
                if ($delivery->withdrawal_id) $this->event((string) $delivery->withdrawal_id, null, 'mail_sent', ['kind' => $delivery->kind, 'attempt' => (int) $delivery->attempts + 1]);
            } catch (\Throwable $error) {
                $this->db->table('dz_withdrawal_deliveries')->where('id', $delivery->id)->update([
                    'status' => 'pending', 'lease_until' => null, 'last_error' => substr($error::class, 0, 191),
                    'available_at' => gmdate('Y-m-d H:i:s', time() + min(3600, 60 * (2 ** min(6, (int) $delivery->attempts)))), 'updated_at' => $this->now(),
                ]);
                if ($delivery->withdrawal_id) $this->event((string) $delivery->withdrawal_id, null, 'mail_failed', ['kind' => $delivery->kind, 'attempt' => (int) $delivery->attempts + 1, 'error_type' => $error::class]);
                if (Log::getFacadeRoot()) Log::error('Withdrawal email pending; retry scheduled.', ['delivery_id' => $delivery->id, 'kind' => $delivery->kind, 'exception_type' => $error::class]);
            }
        }
        $this->db->table('dz_withdrawal_tokens')->where('expires_at', '<', $this->now())->delete();
        $this->db->table('dz_withdrawal_rate_limits')->where('bucket_at', '<', gmdate('Y-m-d H:i:s', time() - 172800))->delete();
    }

    public function sellerId(string $sub): int
    {
        $id = $this->db->table('manufacturer')->where('sub', $sub)->value('id_manufacturer');
        if (!$id) throw new WithdrawalException('Venditore non trovato.', 403);
        return (int) $id;
    }

    public function operations(?int $sellerId = null, int $page = 1): array
    {
        $query = $this->db->table('dz_withdrawals as w');
        if ($sellerId !== null) $query->whereIn('w.id', $this->db->table('dz_withdrawal_items')->where('seller_id', $sellerId)->select('withdrawal_id'));
        $page = max(1, min(1000000, $page));
        $rows = $query->orderByDesc('w.submitted_at')->orderByDesc('w.id')->offset(($page - 1) * 50)->limit(51)->get(['w.*'])->all();
        $hasNext = count($rows) > 50;
        return ['withdrawals' => array_map(fn (object $row): array => $this->serialize($row, $sellerId, true), array_slice($rows, 0, 50)),
            'page' => $page, 'next_page' => $hasNext ? $page + 1 : null];
    }

    public function updateOperation(string $id, array $body, string $actor, ?int $sellerId = null): array
    {
        $status = $body['status'] ?? '';
        if (!is_string($status) || !in_array($status, ['in_progress', 'returned', 'refunded', 'closed'], true)) throw new WithdrawalException('Stato non valido.', 422);
        $details = ['status' => $status, 'actor' => $actor];
        foreach (['note', 'return_address', 'refund_reference'] as $key) {
            $value = $body[$key] ?? '';
            if (!is_string($value) || mb_strlen($value) > 2000) throw new WithdrawalException('Dati operativi non validi.', 422);
            $details[$key] = trim($value);
        }
        if ($status === 'refunded' && $details['refund_reference'] === '') throw new WithdrawalException('Indica il riferimento del rimborso già eseguito.', 422);
        return $this->db->transaction(function () use ($id, $sellerId, $status, $details): array {
            $row = $this->db->table('dz_withdrawals')->where('id', $id)->lockForUpdate()->first();
            if (!$row || ($sellerId !== null && !$this->db->table('dz_withdrawal_items')->where('withdrawal_id', $id)->where('seller_id', $sellerId)->exists())) throw new WithdrawalException('Dichiarazione non trovata.', 404);
            if ($sellerId === null) {
                $this->db->table('dz_withdrawals')->where('id', $id)->update(['status' => $status, 'updated_at' => $this->now()]);
            } else {
                $this->db->table('dz_withdrawal_sellers')->where('withdrawal_id', $id)->where('seller_id', $sellerId)->update(['status' => $status, 'updated_at' => $this->now()]);
            }
            $this->event($id, $sellerId, 'status_changed', $details);
            $row = $this->db->table('dz_withdrawals')->where('id', $id)->first();
            return ['withdrawal' => $this->serialize($row, $sellerId, true)];
        });
    }

    /** An employee resolves missing historical sellers; known assignments cannot be silently rewritten. */
    public function assignSeller(string $id, array $body, string $actor): array
    {
        $sellerId = $body['seller_id'] ?? null;
        $lineIds = $body['order_detail_ids'] ?? null;
        if (!is_int($sellerId) || $sellerId < 1 || !is_array($lineIds) || $lineIds === [] || count($lineIds) > 200) {
            throw new WithdrawalException('Indica venditore e righe da assegnare.', 422);
        }
        foreach ($lineIds as $lineId) if (!is_int($lineId) || $lineId < 1) throw new WithdrawalException('Righe non valide.', 422);
        $lineIds = array_values(array_unique($lineIds));
        return $this->db->transaction(function () use ($id, $sellerId, $lineIds, $actor): array {
            $row = $this->db->table('dz_withdrawals')->where('id', $id)->lockForUpdate()->first();
            $seller = $this->db->table('manufacturer')->where('id_manufacturer', $sellerId)->first();
            if (!$row) throw new WithdrawalException('Dichiarazione non trovata.', 404);
            if (!$seller) throw new WithdrawalException('Venditore non trovato.', 422);
            $items = $this->db->table('dz_withdrawal_items')->where('withdrawal_id', $id)->whereIn('order_detail_id', $lineIds)->get();
            if (count($items) !== count($lineIds)) throw new WithdrawalException('Righe non presenti nella dichiarazione.', 422);
            $changed = [];
            foreach ($items as $item) {
                if ($item->seller_id !== null) {
                    throw new WithdrawalException('La riga ha già un venditore verificato. Richiede una rettifica operativa distinta.', 409);
                }
                if ($item->seller_id === null) $changed[] = (int) $item->order_detail_id;
            }
            if ($changed !== []) {
                $this->db->table('dz_withdrawal_items')->where('withdrawal_id', $id)->whereIn('order_detail_id', $changed)->update(['seller_id' => $sellerId]);
                $this->db->table('dz_withdrawal_sellers')->insertOrIgnore(['withdrawal_id' => $id, 'seller_id' => $sellerId, 'status' => 'received', 'updated_at' => $this->now()]);
                $this->event($id, $sellerId, 'seller_assigned', ['actor' => $actor, 'order_detail_ids' => $changed]);
                $payload = $this->cipher->open((string) $row->payload_ciphertext);
                $payload['items'] = array_values(array_filter($payload['items'], static fn (array $item): bool => in_array($item['order_detail_id'], $changed, true)));
                if (filter_var($seller->email, FILTER_VALIDATE_EMAIL)) $this->queue($id, 'seller', (string) $seller->email, $payload, 'assignment:' . $sellerId . ':' . implode(',', $changed));
            }
            return ['withdrawal' => $this->serialize($row, null, true)];
        });
    }

    private function serialize(object $row, ?int $sellerId = null, bool $operations = false): array
    {
        $payload = $this->cipher->open((string) $row->payload_ciphertext);
        $assignments = $this->db->table('dz_withdrawal_items')->where('withdrawal_id', $row->id)->get(['order_detail_id', 'seller_id'])->all();
        if ($sellerId !== null) {
            $lineIds = array_map(static fn (object $item): int => (int) $item->order_detail_id,
                array_filter($assignments, static fn (object $item): bool => (int) $item->seller_id === $sellerId));
            $payload['items'] = array_values(array_filter($payload['items'], static fn (array $item): bool => in_array($item['order_detail_id'], $lineIds, true)));
        }
        $payload['status'] = $sellerId === null ? $row->status : $this->db->table('dz_withdrawal_sellers')->where('withdrawal_id', $row->id)->where('seller_id', $sellerId)->value('status');
        $payload['receipt_status'] = $this->db->table('dz_withdrawal_deliveries')->where('withdrawal_id', $row->id)->where('kind', 'receipt')->value('status') === 'sent' ? 'sent' : 'pending';
        if ($operations) {
            $query = $this->db->table('dz_withdrawal_events')->where('withdrawal_id', $row->id);
            if ($sellerId !== null) $query->where('seller_id', $sellerId);
            $payload['events'] = [];
            foreach ($query->orderBy('id')->get() as $event) $payload['events'][] = ['type' => $event->type, 'created_at' => $this->iso($event->created_at), ...$this->cipher->open((string) $event->details_ciphertext)];
            if ($sellerId === null) {
                $payload['assignments'] = $assignments;
                $payload['deliveries'] = $this->db->table('dz_withdrawal_deliveries')->where('withdrawal_id', $row->id)
                    ->get(['kind', 'status', 'attempts', 'last_error', 'updated_at'])->all();
                $payload['sellers'] = $this->db->table('dz_withdrawal_sellers')->where('withdrawal_id', $row->id)->get(['seller_id', 'status', 'updated_at'])->all();
            }
        }
        return $payload;
    }

    private function event(string $id, ?int $sellerId, string $type, array $details): void
    {
        $this->db->table('dz_withdrawal_events')->insert(['withdrawal_id' => $id, 'seller_id' => $sellerId, 'type' => $type,
            'details_ciphertext' => $this->cipher->seal($details), 'created_at' => $this->now()]);
    }

    private function now(): string { return gmdate('Y-m-d H:i:s'); }
    private function iso(string $date): string { return str_replace(' ', 'T', $date) . 'Z'; }
}
