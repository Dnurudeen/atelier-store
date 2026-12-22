<?php

namespace App\Services;

use App\Models\InboxNotification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SubOrder;
use App\Support\OrderStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    /**
     * Move a seller shipment to a new status, enforcing the lifecycle rules.
     *
     * @param  string  $actor  vendor|customer|admin|system
     * @param  array{tracking_number?: ?string, carrier?: ?string, proof_url?: ?string, reason?: ?string, shipment_provider_id?: ?int, shipping_method?: ?string, confirmed_by?: ?string}  $extra
     */
    public function transition(SubOrder $subOrder, string $to, string $actor, array $extra = []): SubOrder
    {
        $result = DB::transaction(function () use ($subOrder, $to, $actor, $extra) {
            /** @var SubOrder $subOrder */
            $subOrder = SubOrder::with('order', 'items')->lockForUpdate()->findOrFail($subOrder->id);
            $from = (string) $subOrder->status;
            $to = $to === 'completed' ? OrderStatus::DELIVERED : $to;

            // Re-sending the current status only updates the shipping reference.
            if ($from === $to) {
                if ($to === OrderStatus::SHIPPED && ! empty($extra['tracking_number'])) {
                    $subOrder->tracking_number = $extra['tracking_number'];
                    if (! empty($extra['carrier'])) {
                        $subOrder->shipping_carrier = $extra['carrier'];
                    }
                    $subOrder->save();
                }

                return [$subOrder, false];
            }

            if ($actor !== 'system' && ! $subOrder->order?->isFulfillable() && $to !== OrderStatus::CANCELLED) {
                throw ValidationException::withMessages([
                    'status' => ['This order has not been paid yet.'],
                ]);
            }

            if (! OrderStatus::canTransition($from, $to)) {
                throw ValidationException::withMessages([
                    'status' => ["An order that is ".str_replace('_', ' ', $from)." cannot be marked ".str_replace('_', ' ', $to).'.'],
                ]);
            }

            if ($actor === 'customer') {
                $allowed = ($to === OrderStatus::CANCELLED && OrderStatus::customerCancellable($from))
                    || ($to === OrderStatus::DELIVERED && in_array($from, [OrderStatus::SHIPPED, OrderStatus::DELIVERY_FAILED], true));
                if (! $allowed) {
                    throw ValidationException::withMessages([
                        'status' => [$to === OrderStatus::CANCELLED ? 'This order can no longer be cancelled.' : 'This package cannot be confirmed yet.'],
                    ]);
                }
            }

            // Sellers never self-declare delivery: the buyer, an admin or auto-confirmation does.
            if ($actor === 'vendor' && ! in_array($to, OrderStatus::VENDOR_SETTABLE, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Delivery is confirmed by the customer when they scan the label or confirm receipt.'],
                ]);
            }

            $subOrder->status = $to;

            if (! empty($extra['tracking_number'])) {
                $subOrder->tracking_number = $extra['tracking_number'];
            }
            if (! empty($extra['carrier'])) {
                $subOrder->shipping_carrier = $extra['carrier'];
            }
            if (! empty($extra['proof_url'])) {
                $subOrder->shipping_proof_url = $extra['proof_url'];
            }

            if ($to === OrderStatus::READY_TO_SHIP) {
                $this->preparePackage($subOrder, $extra);
            }

            if ($to === OrderStatus::SHIPPED) {
                // Every seller submits their shipping reference right after shipment.
                if ($actor === 'vendor' && (! $subOrder->tracking_number || ! $subOrder->shipping_carrier)) {
                    throw ValidationException::withMessages([
                        'tracking_number' => ['Enter the courier and tracking/waybill number for this shipment.'],
                    ]);
                }
                $subOrder->shipped_at ??= now();
            }

            if ($to === OrderStatus::DELIVERY_FAILED) {
                $subOrder->delivery_failed_at = now();
                $subOrder->delivery_attempts = (int) $subOrder->delivery_attempts + 1;
                $subOrder->delivery_failure_reason = $extra['reason'] ?? null;
            }

            if ($to === OrderStatus::DELIVERED) {
                $subOrder->shipped_at ??= now();
                $subOrder->delivered_at ??= now();
                $subOrder->delivery_confirmed_by = $extra['confirmed_by'] ?? match ($actor) {
                    'customer' => 'buyer',
                    'system' => 'auto',
                    default => $actor,
                };
                if ($subOrder->order?->isPayOnDelivery()) {
                    // The courier collected the cash on the doorstep.
                    $subOrder->cod_collected = $subOrder->cod_amount;
                }
            }

            if ($to === OrderStatus::RETURNED) {
                $subOrder->returned_at ??= now();
            }

            if ($to === OrderStatus::CANCELLED) {
                $subOrder->cancelled_at = now();
                $subOrder->cancelled_by = $actor;
                $subOrder->cancel_reason = $extra['reason'] ?? null;
                if ($subOrder->order?->payment_status === 'paid') {
                    $subOrder->refund_status = 'pending';
                }
                if ($subOrder->order?->isFulfillable()) {
                    foreach ($subOrder->items as $item) {
                        Product::where('id', $item->product_id)->where('sold_count', '>=', $item->quantity)->decrement('sold_count', $item->quantity);
                    }
                }
                $this->releaseStock($subOrder);
            }

            if ($to === OrderStatus::RETURNED) {
                if ($subOrder->order?->payment_status === 'paid') {
                    $subOrder->refund_status = 'pending';
                }
                // Never delivered: the package comes straight back to the seller's shelf.
                if ($from === OrderStatus::DELIVERY_FAILED || $from === OrderStatus::SHIPPED) {
                    $this->releaseStock($subOrder);
                }
            }

            $subOrder->save();
            $this->settleCashOnDelivery($subOrder);
            $subOrder->order?->syncStatus();

            return [$subOrder, true];
        });

        [$subOrder, $changed] = $result;
        if ($changed) {
            $this->notifyTransition($subOrder, (string) $subOrder->status, $actor);
        }

        return $subOrder;
    }

    /** Create the package: a unique package code and a secret token printed as a QR on the label. */
    private function preparePackage(SubOrder $subOrder, array $extra): void
    {
        $subOrder->ready_to_ship_at = now();
        if (! empty($extra['shipment_provider_id'])) {
            $subOrder->shipment_provider_id = (int) $extra['shipment_provider_id'];
            $subOrder->shipping_method = 'drop_off';
        }
        if (! empty($extra['shipping_method'])) {
            $subOrder->shipping_method = $extra['shipping_method'];
        }
        $subOrder->shipping_method ??= 'seller_courier';

        if (! $subOrder->package_code) {
            $state = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) ($subOrder->order?->shipping_snapshot['state'] ?? 'NG')), 0, 3)) ?: 'NG';
            do {
                $code = 'AT-'.$state.'-'.$subOrder->id.'-'.strtoupper(Str::random(6));
            } while (SubOrder::where('package_code', $code)->exists());
            $subOrder->package_code = $code;
        }
        if (! $subOrder->label_token) {
            $subOrder->label_token = Str::random(40);
        }
    }

    /** A pay-on-delivery order is fully paid once every live shipment's cash was collected. */
    private function settleCashOnDelivery(SubOrder $subOrder): void
    {
        $order = $subOrder->order;
        if (! $order || ! $order->isPayOnDelivery() || $order->payment_status !== Order::COD_PENDING) {
            return;
        }

        $statuses = $order->subOrders()->pluck('status')->all();
        $live = array_diff($statuses, [OrderStatus::CANCELLED, OrderStatus::EXPIRED]);
        if ($live === [] || array_diff($live, OrderStatus::EARNED) !== []) {
            return;
        }

        $order->payment_status = 'paid';
        $order->save();
        Payment::where('order_id', $order->id)->update(['status' => 'success', 'amount' => $order->subOrders()->sum('cod_collected')]);
    }

    public function createPackage(SubOrder $subOrder, string $actor, ?int $providerId, ?string $method): SubOrder
    {
        return $this->transition($subOrder, OrderStatus::READY_TO_SHIP, $actor, [
            'shipment_provider_id' => $providerId,
            'shipping_method' => $method,
        ]);
    }

    public function markShipped(SubOrder $subOrder, string $actor, string $carrier, string $tracking, ?string $proofUrl = null): SubOrder
    {
        return $this->transition($subOrder, OrderStatus::SHIPPED, $actor, [
            'carrier' => $carrier,
            'tracking_number' => $tracking,
            'proof_url' => $proofUrl,
        ]);
    }

    public function confirmDelivered(SubOrder $subOrder, string $actor, ?string $by = null): SubOrder
    {
        return $this->transition($subOrder, OrderStatus::DELIVERED, $actor, ['confirmed_by' => $by]);
    }

    public function markDeliveryFailed(SubOrder $subOrder, string $actor, ?string $reason): SubOrder
    {
        return $this->transition($subOrder, OrderStatus::DELIVERY_FAILED, $actor, ['reason' => $reason]);
    }

    /** Confirm shipments the buyer never confirmed or disputed, $days after they shipped. */
    public function autoConfirmShipped(int $days = 7): int
    {
        $count = 0;
        SubOrder::query()
            ->where('status', OrderStatus::SHIPPED)
            ->where('shipped_at', '<', now()->subDays($days))
            ->whereDoesntHave('returns')
            ->orderBy('id')
            ->each(function (SubOrder $sub) use (&$count) {
                try {
                    $this->transition($sub, OrderStatus::DELIVERED, 'system', ['confirmed_by' => 'auto']);
                    $count++;
                } catch (ValidationException) {
                    // Skip shipments that moved on in the meantime.
                }
            });

        return $count;
    }

    private function notifyTransition(SubOrder $subOrder, string $to, string $actor): void
    {
        $order = $subOrder->order;
        if (! $order) {
            return;
        }
        $subOrder->loadMissing('store');
        $link = '/account/orders/'.$order->id;
        $store = $subOrder->store?->name ?? 'The seller';

        $customer = match ($to) {
            OrderStatus::PROCESSING => ['Order being prepared', "{$store} is packing your items from order {$order->order_number}."],
            OrderStatus::READY_TO_SHIP => ['Package ready to ship', "{$store} has packed your items from order {$order->order_number}."],
            OrderStatus::SHIPPED => ['Your package is on the way', "{$store} shipped part of order {$order->order_number}".($subOrder->tracking_number ? ' ('.trim(($subOrder->shipping_carrier ? $subOrder->shipping_carrier.' ' : '').$subOrder->tracking_number).').' : '.').' Scan the label or tap "Confirm received" once it arrives.'],
            OrderStatus::DELIVERY_FAILED => ['Delivery attempt failed', "We couldn't deliver your package from {$store}".($subOrder->delivery_failure_reason ? ": {$subOrder->delivery_failure_reason}." : '.').' The seller will arrange another attempt.'],
            OrderStatus::DELIVERED => $actor === 'customer' ? null : ['Package delivered', "Your items from {$store} were delivered. Enjoy! You can now rate them."],
            OrderStatus::CANCELLED => $actor === 'customer' ? null : ['Package cancelled', "{$store} cancelled part of order {$order->order_number}".($subOrder->cancel_reason ? ": {$subOrder->cancel_reason}" : '.').($subOrder->refund_status === 'pending' ? ' A full refund is on its way.' : '')],
            default => null,
        };
        if ($customer) {
            InboxNotification::notify($order->user_id, 'order', $customer[0], $customer[1], $link);
        }

        if ($to === OrderStatus::DELIVERED) {
            $earning = (float) $subOrder->vendor_earning - (float) $subOrder->cod_collected;
            $how = match ($subOrder->delivery_confirmed_by) {
                'buyer' => 'The customer confirmed receipt.',
                'auto' => 'It was confirmed automatically after the confirmation window.',
                default => 'Delivery was confirmed.',
            };
            InboxNotification::notify($subOrder->store?->user_id, 'order', 'Package delivered', "Order {$order->order_number} was delivered. {$how} ".($earning >= 0
                ? '₦'.number_format($earning).' was added to your balance.'
                : '₦'.number_format(-$earning).' commission on this pay-on-delivery sale is due.'), '/vendor/transactions');
        }

        if ($to === OrderStatus::CANCELLED && $actor === 'customer') {
            InboxNotification::notify($subOrder->store?->user_id, 'order', 'Order cancelled by customer', "Order {$order->order_number} was cancelled before shipping. Stock has been restored.", '/vendor/orders/'.$subOrder->id);
        }
    }

    /** Put reserved stock back on the shelf. */
    public function releaseStock(SubOrder $subOrder): void
    {
        foreach ($subOrder->items as $item) {
            if ($item->product_variant_id) {
                ProductVariant::where('id', $item->product_variant_id)->increment('stock', $item->quantity);
            }
            Product::where('id', $item->product_id)->increment('stock', $item->quantity);
        }
    }

    /**
     * Expire unpaid checkouts older than $minutes and release their stock.
     */
    public function expireStalePending(int $minutes = 30): int
    {
        $count = 0;
        $this->endFinishedHolidays();

        Order::query()
            ->where('payment_status', 'pending')
            ->where('created_at', '<', now()->subMinutes($minutes))
            ->orderBy('id')
            ->each(function (Order $order) use (&$count) {
                if ($this->expireOrder($order, 'abandoned')) {
                    $count++;
                }
            });

        return $count;
    }

    /** Bring stores back online once their holiday end date has passed. */
    public function endFinishedHolidays(): int
    {
        return \App\Models\Store::query()
            ->where('on_holiday', true)
            ->whereNotNull('holiday_until')
            ->where('holiday_until', '<', now()->toDateString())
            ->update(['on_holiday' => false, 'holiday_until' => null, 'holiday_message' => null]);
    }

    /** Mark an unpaid order as failed/expired and release its stock. Returns false if it was already settled. */
    public function expireOrder(Order $order, string $paymentStatus = 'failed', ?string $reason = null): bool
    {
        return DB::transaction(function () use ($order, $paymentStatus, $reason) {
            $order = Order::with('subOrders.items')->lockForUpdate()->find($order->id);
            if (! $order || $order->payment_status !== 'pending') {
                return false;
            }

            foreach ($order->subOrders as $subOrder) {
                if ($subOrder->status !== OrderStatus::PENDING) {
                    continue;
                }
                $this->releaseStock($subOrder);
                $subOrder->status = OrderStatus::EXPIRED;
                $subOrder->save();
            }

            $order->payment_status = $paymentStatus;
            $order->save();
            $order->syncStatus();
            app(VoucherService::class)->release($order);

            Payment::where('order_id', $order->id)->where('status', 'pending')->update([
                'status' => $paymentStatus === 'abandoned' ? 'abandoned' : 'failed',
                'failure_reason' => $reason,
            ]);

            return true;
        });
    }
}
