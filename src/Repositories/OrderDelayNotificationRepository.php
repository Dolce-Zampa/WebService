<?php

declare(strict_types=1);

namespace PS\Webservice\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\LazyCollection;

final class OrderDelayNotificationRepository
{
    private const LOGS = 'order_delay_mail_logs';

    public function __construct(private readonly Manager $db)
    {
    }

    /** @return LazyCollection<int, object> */
    public function candidates(): LazyCollection
    {
        return $this->eligibleOrders()->select('o.id_order')
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from(self::LOGS . ' as notice')
                    ->whereColumn('notice.id_order', 'o.id_order')->where('notice.status', 'sent');
            })
            ->lazyById(100, 'o.id_order', 'id_order');
    }

    public function findEligible(int $orderId): ?object
    {
        return $this->eligibleOrders()->where('o.id_order', $orderId)
            ->first(['o.id_order', 'o.reference', 'o.date_add', 'o.id_lang', 'o.id_shop', 'c.email', 'c.firstname']);
    }

    /** Read current production times in the order's shop and language. */
    public function products(object $order): array
    {
        return $this->db->table('order_detail as detail')
            ->join('product as product', 'product.id_product', '=', 'detail.product_id')
            ->join('product_lang as lang', function ($join) use ($order): void {
                $join->on('lang.id_product', '=', 'product.id_product')
                    ->where('lang.id_lang', '=', (int) $order->id_lang)
                    ->where('lang.id_shop', '=', (int) $order->id_shop);
            })
            ->where('detail.id_order', (int) $order->id_order)
            ->where('product.is_virtual', 0)
            ->whereColumn('detail.product_quantity', '>', 'detail.product_quantity_refunded')
            ->whereColumn('detail.product_quantity', '>', 'detail.product_quantity_return')
            ->orderBy('detail.id_order_detail')
            ->get(['detail.product_name', 'lang.available_now'])->all();
    }

    public function claim(int $orderId, DateTimeImmutable $now): ?string
    {
        $timestamp = $this->timestamp($now);
        $this->db->table(self::LOGS)->insertOrIgnore([
            'id_order' => $orderId, 'status' => 'pending', 'attempts' => 0,
            'created_at' => $timestamp, 'updated_at' => $timestamp,
        ]);

        $token = bin2hex(random_bytes(16));
        $claimed = $this->db->table(self::LOGS)->where('id_order', $orderId)
            ->where(function (Builder $query) use ($timestamp): void {
                $query->whereIn('status', ['pending', 'failed'])
                    ->orWhere(function (Builder $query) use ($timestamp): void {
                        $query->where('status', 'sending')->where('locked_until', '<=', $timestamp);
                    });
            })->update([
                'status' => 'sending', 'claim_token' => $token,
                'attempts' => $this->db->getConnection()->raw('attempts + 1'),
                'locked_until' => $this->timestamp($now->modify('+15 minutes')),
                'failure_code' => null, 'updated_at' => $timestamp,
            ]);

        return $claimed === 1 ? $token : null;
    }

    public function finish(int $orderId, string $token, string $status, DateTimeImmutable $now, ?string $failureCode = null): void
    {
        $this->db->table(self::LOGS)->where('id_order', $orderId)
            ->where('status', 'sending')->where('claim_token', $token)->update([
                'status' => $status, 'claim_token' => null, 'locked_until' => null,
                'sent_at' => $status === 'sent' ? $this->timestamp($now) : null,
                'failure_code' => $failureCode === null ? null : substr($failureCode, 0, 80),
                'updated_at' => $this->timestamp($now),
            ]);
    }

    private function eligibleOrders(): Builder
    {
        return $this->db->table('orders as o')
            ->join('order_state as state', 'state.id_order_state', '=', 'o.current_state')
            ->join('customer as c', 'c.id_customer', '=', 'o.id_customer')
            ->where('o.valid', 1)->where('state.paid', 1)
            ->where('state.shipped', 0)->where('state.delivery', 0)
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from('order_history as history')
                    ->join('order_state as past_state', 'past_state.id_order_state', '=', 'history.id_order_state')
                    ->whereColumn('history.id_order', 'o.id_order')
                    ->where(function (Builder $query): void {
                        $query->where('past_state.shipped', 1)->orWhere('past_state.delivery', 1);
                    });
            })
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')->from('configuration as cfg')
                    ->whereIn('cfg.name', ['PS_OS_CANCELED', 'PS_OS_REFUND', 'PS_OS_ERROR'])
                    ->whereColumn('cfg.value', 'o.current_state')
                    ->where(function (Builder $query): void {
                        $query->whereNull('cfg.id_shop')->orWhere('cfg.id_shop', 0)->orWhereColumn('cfg.id_shop', 'o.id_shop');
                    });
            });
    }

    private function timestamp(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
