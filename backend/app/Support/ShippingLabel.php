<?php

namespace App\Support;

use App\Models\Store;
use App\Models\SubOrder;

/** Everything printed on a package label (mirrors the Jumia Vendor Center label). */
final class ShippingLabel
{
    public static function payload(SubOrder $sub, Store $store): array
    {
        $sub->loadMissing(['items', 'order', 'shipmentProvider']);
        $order = $sub->order;
        $ship = (array) ($order?->shipping_snapshot ?? []);
        $provider = $sub->shipmentProvider;
        $cod = (bool) $order?->isPayOnDelivery();

        return [
            'id' => $sub->id,
            'status' => $sub->status,
            'package_code' => $sub->package_code,
            'scan_token' => $sub->label_token,
            'scan_url' => rtrim((string) config('app.frontend_url'), '/').'/scan/'.$sub->label_token,
            'sorting_code' => self::sortingCode((string) ($ship['state'] ?? '')),
            'order_number' => $order?->order_number,
            'order_date' => $order?->created_at?->toDateString(),
            'payment_type' => $cod ? 'pay_on_delivery' : 'prepaid',
            'amount_to_collect' => $cod ? (float) $sub->cod_amount : 0.0,
            'shipping_method' => $sub->shipping_method,
            'origin' => $provider
                ? ['name' => $provider->name, 'address' => $provider->address, 'city' => $provider->city, 'state' => $provider->state, 'opening_hours' => $provider->opening_hours]
                : ['name' => $store->name, 'address' => $store->location, 'city' => null, 'state' => null, 'opening_hours' => null],
            'destination' => ['city' => $ship['city'] ?? null, 'state' => $ship['state'] ?? null],
            'ship_to' => [
                'name' => $ship['full_name'] ?? null,
                'phone' => $ship['phone'] ?? null,
                'address' => $ship['address_line'] ?? null,
                'city' => $ship['city'] ?? null,
                'state' => $ship['state'] ?? null,
                'postal_code' => $ship['postal_code'] ?? null,
            ],
            'sold_by' => $store->name,
            'items' => $sub->items->map(fn ($i) => [
                'name' => $i->product_name,
                'variant' => $i->variant_name,
                'quantity' => (int) $i->quantity,
            ])->values(),
            'carrier' => $sub->shipping_carrier,
            'tracking_number' => $sub->tracking_number,
            'ready_to_ship_at' => $sub->ready_to_ship_at?->toIso8601String(),
        ];
    }

    /** What a barcode scan shows before/after shipping (no buyer contact details). */
    public static function scanSummary(SubOrder $sub): array
    {
        $sub->loadMissing(['items', 'order', 'store']);
        $ship = (array) ($sub->order?->shipping_snapshot ?? []);

        return [
            'id' => $sub->id,
            'package_code' => $sub->package_code,
            'status' => $sub->status,
            'order_number' => $sub->order?->order_number,
            'sold_by' => $sub->store?->name,
            'destination' => ['city' => $ship['city'] ?? null, 'state' => $ship['state'] ?? null],
            'items' => $sub->items->sum('quantity'),
            'payment_type' => $sub->order?->isPayOnDelivery() ? 'pay_on_delivery' : 'prepaid',
            'amount_to_collect' => $sub->order?->isPayOnDelivery() ? (float) $sub->cod_amount : 0.0,
            'carrier' => $sub->shipping_carrier,
            'tracking_number' => $sub->tracking_number,
            'shipped_at' => $sub->shipped_at?->toIso8601String(),
        ];
    }

    /** Barcode scanners and typing produce stray spaces/case; package codes are uppercase. */
    public static function normaliseCode(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($code)));
    }

    /** Short sorting code from the destination state, e.g. "Lagos" → "LAG". */
    public static function sortingCode(string $state): string
    {
        $letters = strtoupper(preg_replace('/[^A-Za-z]/', '', $state));

        return $letters === '' ? 'NG' : substr($letters, 0, 3);
    }
}
