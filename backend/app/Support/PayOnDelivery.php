<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Pay on delivery is offered per seller, depending on whether their shipping service can
 * collect cash. An order can be paid on delivery only when every seller in it offers it.
 */
final class PayOnDelivery
{
    public static function enabled(): bool
    {
        return filter_var(Setting::getValue('pay_on_delivery_enabled', '1'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array<int, array{id?: int, name?: string, accepts_pay_on_delivery?: bool}|\App\Models\Store>  $stores
     * @return array{available: bool, reason: ?string, blocking_stores: array<int, string>}
     */
    public static function availability(array $stores): array
    {
        if (! self::enabled()) {
            return ['available' => false, 'reason' => 'Pay on delivery is not available right now.', 'blocking_stores' => []];
        }
        if ($stores === []) {
            return ['available' => false, 'reason' => null, 'blocking_stores' => []];
        }

        $blocking = [];
        foreach ($stores as $store) {
            $accepts = is_array($store) ? (bool) ($store['accepts_pay_on_delivery'] ?? false) : (bool) $store->accepts_pay_on_delivery;
            if (! $accepts) {
                $blocking[] = (string) (is_array($store) ? ($store['name'] ?? 'A seller') : $store->name);
            }
        }

        return [
            'available' => $blocking === [],
            'reason' => $blocking === [] ? null : 'Pay on delivery isn\'t offered by '.implode(', ', $blocking).'.',
            'blocking_stores' => $blocking,
        ];
    }
}
