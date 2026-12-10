<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A drop-off centre or courier a seller can hand packages to. */
class ShipmentProvider extends Model
{
    public const TYPES = ['drop_off', 'courier'];

    protected $fillable = [
        'name', 'type', 'address', 'city', 'state', 'opening_hours', 'supports_pay_on_delivery', 'is_active',
    ];

    protected $casts = [
        'supports_pay_on_delivery' => 'boolean',
        'is_active' => 'boolean',
    ];
}
