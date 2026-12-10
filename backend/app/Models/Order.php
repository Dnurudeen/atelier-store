<?php

namespace App\Models;

use App\Support\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    protected $fillable = [
        'order_number', 'user_id', 'address_id', 'status', 'payment_status', 'payment_method',
        'subtotal', 'shipping_total', 'discount_total', 'coupon_code', 'total', 'paystack_reference', 'shipping_snapshot',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'shipping_total' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'total' => 'decimal:2',
        'shipping_snapshot' => 'array',
    ];

    public const PREPAID = 'prepaid';
    public const PAY_ON_DELIVERY = 'pay_on_delivery';

    /** Payment status of a pay-on-delivery order before the cash is collected. */
    public const COD_PENDING = 'cod_pending';

    /** Payment statuses under which sellers can see and fulfil an order. */
    public const FULFILLABLE_PAYMENT = ['paid', 'refund_due', self::COD_PENDING];

    public function isPayOnDelivery(): bool
    {
        return $this->payment_method === self::PAY_ON_DELIVERY;
    }

    /** Paid online, or a pay-on-delivery order awaiting collection. */
    public function isFulfillable(): bool
    {
        return $this->payment_status === 'paid'
            || ($this->isPayOnDelivery() && $this->payment_status === self::COD_PENDING);
    }

    /** Recompute the customer-facing status from the per-seller shipments. */
    public function syncStatus(): void
    {
        $statuses = $this->subOrders()->pluck('status')->all();
        $status = OrderStatus::rollUp($statuses, $this->isFulfillable() ? 'paid' : (string) $this->payment_status);
        if ($status !== $this->status) {
            $this->status = $status;
            $this->save();
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    public function subOrders(): HasMany
    {
        return $this->hasMany(SubOrder::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }
}
