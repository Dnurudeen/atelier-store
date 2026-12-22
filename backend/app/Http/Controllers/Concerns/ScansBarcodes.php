<?php

namespace App\Http\Controllers\Concerns;

use App\Models\SubOrder;
use App\Services\OrderService;
use App\Support\OrderStatus;
use App\Support\ShippingLabel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Barcode scan = hand-over. Scanning the package barcode (phone camera or a USB scanner)
 * moves a package from Ready to ship (or a failed delivery) to Shipped, once the courier
 * and tracking reference are entered. The label's QR code is only for the customer.
 */
trait ScansBarcodes
{
    protected function handleBarcodeScan(Request $request, ?int $storeId, string $actor): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:80'],
            'carrier' => ['nullable', 'string', 'max:120'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
        ]);

        $sub = SubOrder::query()
            ->where('package_code', ShippingLabel::normaliseCode($data['code']))
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->first();
        if (! $sub) {
            return response()->json(['message' => 'No package with this barcode was found in your store.'], 404);
        }

        if (! in_array($sub->status, [OrderStatus::READY_TO_SHIP, OrderStatus::DELIVERY_FAILED], true)) {
            $message = match ($sub->status) {
                OrderStatus::SHIPPED => 'This package is already marked as shipped.',
                OrderStatus::DELIVERED, 'completed' => 'This package has already been delivered.',
                OrderStatus::CANCELLED => 'This order was cancelled. Do not ship it.',
                OrderStatus::RETURNED => 'This package was returned.',
                default => 'Create the package first.',
            };

            return response()->json(['message' => $message, 'data' => ShippingLabel::scanSummary($sub)], 422);
        }

        $carrier = trim((string) ($data['carrier'] ?? '')) ?: $sub->shipping_carrier;
        $tracking = trim((string) ($data['tracking_number'] ?? ''));
        if (! $carrier || $tracking === '') {
            // First scan: show the package and ask for the courier reference.
            return response()->json(['data' => ShippingLabel::scanSummary($sub), 'needs_reference' => true]);
        }

        $sub = app(OrderService::class)->markShipped($sub, $actor, $carrier, $tracking);

        return response()->json([
            'data' => ShippingLabel::scanSummary($sub->fresh(['items', 'order', 'store'])),
            'needs_reference' => false,
            'message' => 'Package marked as shipped.',
        ]);
    }
}
