<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Store;

/**
 * Shipping cost of one seller's package.
 *
 * Sellers set a shipping estimate on each product when they upload it (it also covers a
 * return trip). A seller's items travel together in one package, so the package costs the
 * highest estimate among its items. Products without an estimate use the store's flat fee.
 */
final class Shipping
{
    public static function productFee(?Product $product, ?Store $store): float
    {
        if ($product && $product->shipping_fee !== null) {
            return round((float) $product->shipping_fee, 2);
        }

        return round((float) ($store?->shipping_fee ?? 0), 2);
    }

    /**
     * @param  iterable<Product>  $products
     */
    public static function forPackage(iterable $products, ?Store $store): float
    {
        $fee = null;
        foreach ($products as $product) {
            $fee = max($fee ?? 0, self::productFee($product, $store));
        }

        return $fee ?? round((float) ($store?->shipping_fee ?? 0), 2);
    }
}
