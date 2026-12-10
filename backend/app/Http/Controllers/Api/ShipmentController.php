<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PersonalAccessToken;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\OrderService;
use App\Support\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Scanning a package label. The QR on the label opens /scan/{token} on any phone:
 *  - the seller scans when handing it over → shipped (with their shipping reference),
 *  - the buyer scans when it arrives → delivered (releases the seller's earning),
 *  - an admin / logistics user can record shipped, delivered or a failed attempt.
 * The public lookup never reveals personal details.
 */
class ShipmentController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function show(Request $request, string $token)
    {
        $sub = $this->findByToken($token);
        $user = $this->optionalUser($request);

        return response()->json(['data' => $this->publicView($sub, $user)]);
    }

    public function scan(Request $request, string $token)
    {
        $sub = $this->findByToken($token);
        $user = $request->user();
        $role = $this->roleFor($sub, $user);
        if (! $role) {
            return response()->json(['message' => 'This package belongs to another account.'], 403);
        }

        $data = $request->validate([
            'action' => ['required', 'in:ship,deliver,fail'],
            'carrier' => ['nullable', 'string', 'max:120'],
            'tracking_number' => ['nullable', 'string', 'max:120'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if (! in_array($data['action'], $this->actionsFor($sub, $role), true)) {
            throw ValidationException::withMessages(['action' => ['This package is '.str_replace('_', ' ', $sub->status).'; that action is not available.']]);
        }

        match ($data['action']) {
            'ship' => $this->ship($sub, $role, $data),
            'deliver' => $this->orders->confirmDelivered($sub, $role === 'buyer' ? 'customer' : 'admin', $role === 'buyer' ? 'buyer' : 'admin'),
            'fail' => $this->orders->markDeliveryFailed($sub, $role === 'admin' ? 'admin' : 'vendor', $data['reason'] ?? null),
        };

        return response()->json(['data' => $this->publicView($sub->fresh(['order', 'store']), $user), 'message' => 'Package updated.']);
    }

    private function ship(SubOrder $sub, string $role, array $data): void
    {
        $carrier = $data['carrier'] ?? $sub->shipping_carrier;
        $tracking = $data['tracking_number'] ?? $sub->tracking_number;
        if ($role === 'seller' && (! $carrier || ! $tracking)) {
            throw ValidationException::withMessages(['tracking_number' => ['Enter the courier and tracking/waybill number for this shipment.']]);
        }
        $this->orders->transition($sub, OrderStatus::SHIPPED, $role === 'seller' ? 'vendor' : 'admin', [
            'carrier' => $carrier,
            'tracking_number' => $tracking,
        ]);
    }

    private function findByToken(string $token): SubOrder
    {
        abort_unless(strlen($token) >= 20 && strlen($token) <= 64, 404);

        return SubOrder::with(['order', 'store'])->where('label_token', $token)->firstOrFail();
    }

    private function roleFor(SubOrder $sub, ?User $user): ?string
    {
        if (! $user) {
            return null;
        }
        if ($user->role === 'admin') {
            return 'admin';
        }
        if ($sub->store && $sub->store->user_id === $user->id) {
            return 'seller';
        }
        if ($sub->order && $sub->order->user_id === $user->id) {
            return 'buyer';
        }

        return null;
    }

    /** @return array<int, string> */
    private function actionsFor(SubOrder $sub, ?string $role): array
    {
        return match ($role) {
            'seller' => $sub->status === OrderStatus::READY_TO_SHIP || $sub->status === OrderStatus::DELIVERY_FAILED ? ['ship'] : [],
            'buyer' => in_array($sub->status, [OrderStatus::SHIPPED, OrderStatus::DELIVERY_FAILED], true) ? ['deliver'] : [],
            'admin' => array_values(array_filter([
                in_array($sub->status, [OrderStatus::READY_TO_SHIP, OrderStatus::DELIVERY_FAILED], true) ? 'ship' : null,
                in_array($sub->status, [OrderStatus::SHIPPED, OrderStatus::DELIVERY_FAILED], true) ? 'deliver' : null,
                $sub->status === OrderStatus::SHIPPED ? 'fail' : null,
            ])),
            default => [],
        };
    }

    private function publicView(SubOrder $sub, ?User $user): array
    {
        $role = $this->roleFor($sub, $user);
        $ship = (array) ($sub->order?->shipping_snapshot ?? []);

        return [
            'package_code' => $sub->package_code,
            'status' => $sub->status,
            'sold_by' => $sub->store?->name,
            'destination' => ['city' => $ship['city'] ?? null, 'state' => $ship['state'] ?? null],
            'payment_type' => $sub->order?->isPayOnDelivery() ? 'pay_on_delivery' : 'prepaid',
            'carrier' => $sub->shipping_carrier,
            'tracking_number' => $role ? $sub->tracking_number : null,
            'shipped_at' => $sub->shipped_at?->toIso8601String(),
            'delivered_at' => $sub->delivered_at?->toIso8601String(),
            'viewer_role' => $role,
            'signed_in' => (bool) $user,
            'actions' => $this->actionsFor($sub, $role),
            'amount_to_collect' => $role && $sub->order?->isPayOnDelivery() ? (float) $sub->cod_amount : null,
            'order_id' => $role === 'buyer' ? $sub->order_id : null,
            'sub_order_id' => $role === 'seller' ? $sub->id : null,
        ];
    }

    private function optionalUser(Request $request): ?User
    {
        $plain = $request->bearerToken();

        return $plain ? PersonalAccessToken::findToken($plain)?->user : null;
    }
}
