<?php

namespace App\Models;

use App\Support\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubOrder extends Model
{
    protected $fillable = [
        'order_id', 'store_id', 'status', 'subtotal', 'shipping_fee', 'discount',
        'total', 'commission', 'vendor_earning', 'tracking_number',
        'shipped_at', 'delivered_at', 'returned_at', 'statement_id',
        'cancelled_at', 'cancel_reason', 'cancelled_by', 'refund_status',
        'settled_via_split', 'clawback_statement_id',
        'ready_to_ship_at', 'package_code', 'label_token', 'shipment_provider_id', 'shipping_method',
        'shipping_carrier', 'shipping_proof_url', 'delivery_failed_at', 'delivery_attempts',
        'delivery_failure_reason', 'delivery_confirmed_by', 'cod_amount', 'cod_collected',
    ];

    /** The label token is a bearer secret for scanning; only the label endpoint reveals it. */
    protected $hidden = ['label_token'];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'shipping_fee' => 'decimal:2',
        'discount' => 'decimal:2',
        'total' => 'decimal:2',
        'commission' => 'decimal:2',
        'vendor_earning' => 'decimal:2',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'returned_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'settled_via_split' => 'boolean',
        'ready_to_ship_at' => 'datetime',
        'delivery_failed_at' => 'datetime',
        'delivery_attempts' => 'integer',
        'cod_amount' => 'decimal:2',
        'cod_collected' => 'decimal:2',
    ];

    protected $appends = ['allowed_transitions', 'refund_amount'];

    /**
     * What the customer gets back for this whole shipment. Once it has been shipped, the
     * seller's shipping fee is kept: it covers the return trip.
     */
    public function getRefundAmountAttribute(): float
    {
        $total = (float) $this->total - (float) $this->discount;
        if ($this->status === OrderStatus::RETURNED && $this->shipped_at) {
            $total -= (float) $this->shipping_fee;
        }

        return round(max(0, $total), 2);
    }

    /** Next statuses the seller may move this shipment to. */
    public function getAllowedTransitionsAttribute(): array
    {
        if ($this->status === OrderStatus::PENDING) {
            return [];
        }

        return array_values(array_intersect(OrderStatus::nextFor((string) $this->status), OrderStatus::VENDOR_SETTABLE));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function shipmentProvider(): BelongsTo
    {
        return $this->belongsTo(ShipmentProvider::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(ReturnRequest::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
