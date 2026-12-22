<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\ShipmentProvider;
use App\Models\SubOrder;
use App\Services\OrderService;
use App\Services\StatementService;
use App\Support\OrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesMarketplaceData;
use Tests\TestCase;

/**
 * Client brief "Vendor Center logic": no buyer contact before the label, package → label (QR) →
 * shipping reference → scan/confirm delivery, per-product shipping fees, and pay on delivery.
 */
class VendorCenterFulfilmentTest extends TestCase
{
    use CreatesMarketplaceData;
    use RefreshDatabase;

    private function address(): array
    {
        return [
            'full_name' => 'Ada Buyer',
            'phone' => '08012345678',
            'address_line' => '12 Admiralty Way',
            'city' => 'Lekki',
            'state' => 'Lagos',
        ];
    }

    private function checkout($buyer, array $items, array $extra = [])
    {
        return $this->withHeaders($this->authHeaders($buyer))->postJson('/api/v1/checkout', array_merge([
            'items' => $items,
            'shipping_address' => $this->address(),
        ], $extra));
    }

    /** A paid order placed through checkout so the shipping snapshot is real. */
    private function paidThroughCheckout(): array
    {
        [$vendor, $store] = $this->makeVendor();
        $buyer = $this->makeUser();
        $product = $this->makeProduct($store, null, ['price' => 10000]);
        $reference = $this->checkout($buyer, [['product_id' => $product->id, 'quantity' => 1]])->assertOk()->json('data.reference');
        $this->postJson('/api/v1/webhooks/paystack', ['event' => 'charge.success', 'data' => ['reference' => $reference]])->assertOk();

        return [$vendor, $store, $buyer, SubOrder::where('store_id', $store->id)->firstOrFail()];
    }

    private function packAndShip($vendor, SubOrder $sub): void
    {
        $this->withHeaders($this->authHeaders($vendor))
            ->postJson("/api/v1/vendor/orders/{$sub->id}/package", ['shipping_method' => 'seller_courier'])->assertOk();
        $this->withHeaders($this->authHeaders($vendor))
            ->postJson("/api/v1/vendor/orders/{$sub->id}/ship", ['carrier' => 'GIG Logistics', 'tracking_number' => 'GIG-777'])->assertOk();
    }

    // --- State machine ---------------------------------------------------------------

    public function test_transition_matrix_follows_the_vendor_center_pipeline(): void
    {
        $this->assertTrue(OrderStatus::canTransition('paid', 'ready_to_ship'));
        $this->assertTrue(OrderStatus::canTransition('processing', 'ready_to_ship'));
        $this->assertTrue(OrderStatus::canTransition('ready_to_ship', 'shipped'));
        $this->assertTrue(OrderStatus::canTransition('shipped', 'delivery_failed'));
        $this->assertTrue(OrderStatus::canTransition('delivery_failed', 'shipped'));
        $this->assertTrue(OrderStatus::canTransition('delivery_failed', 'returned'));
        $this->assertFalse(OrderStatus::canTransition('paid', 'shipped'));
        $this->assertFalse(OrderStatus::canTransition('paid', 'delivered'));
        $this->assertFalse(OrderStatus::canTransition('ready_to_ship', 'delivered'));
        $this->assertNotContains('delivered', OrderStatus::VENDOR_SETTABLE);

        $this->assertSame('processing', OrderStatus::rollUp(['ready_to_ship'], 'paid'));
        $this->assertSame('shipped', OrderStatus::rollUp(['delivery_failed'], 'paid'));
        $this->assertSame('processing', OrderStatus::rollUp(['paid'], 'cod_pending'));
    }

    // --- No contact before the label --------------------------------------------------

    public function test_buyer_contact_is_hidden_until_the_package_is_ready_to_ship(): void
    {
        [$vendor, , , $sub] = $this->paidThroughCheckout();
        $headers = $this->authHeaders($vendor);

        $list = $this->withHeaders($headers)->getJson('/api/v1/vendor/orders')->assertOk()->getContent();
        $detail = $this->withHeaders($headers)->getJson("/api/v1/vendor/orders/{$sub->id}")->assertOk();
        foreach ([$list, $detail->getContent()] as $body) {
            $this->assertStringNotContainsString('08012345678', $body);
            $this->assertStringNotContainsString('Ada Buyer', $body);
            $this->assertStringNotContainsString('Admiralty', $body);
            $this->assertStringNotContainsString('@atelier.test', $body);
        }
        $detail->assertJsonPath('data.order.shipping_snapshot.city', 'Lekki')
            ->assertJsonPath('data.buyer_contact_visible', false);

        $this->withHeaders($headers)->getJson("/api/v1/vendor/orders/{$sub->id}/label")->assertForbidden();

        $label = $this->withHeaders($headers)
            ->postJson("/api/v1/vendor/orders/{$sub->id}/package", ['shipping_method' => 'seller_courier'])
            ->assertOk()
            ->assertJsonPath('data.ship_to.name', 'Ada Buyer')
            ->assertJsonPath('data.ship_to.phone', '08012345678')
            ->assertJsonPath('data.payment_type', 'prepaid')
            ->assertJsonPath('data.sorting_code', 'LAG')
            ->json('data');
        $this->assertNotEmpty($label['package_code']);
        $this->assertSame(40, strlen($label['scan_token']));
        $this->assertStringEndsWith('/scan/'.$label['scan_token'], $label['scan_url']);

        $this->withHeaders($headers)->getJson("/api/v1/vendor/orders/{$sub->id}")
            ->assertJsonPath('data.buyer_contact_visible', true)
            ->assertJsonPath('data.order.shipping_snapshot.phone', '08012345678')
            ->assertJsonMissingPath('data.label_token');
    }

    public function test_package_can_use_a_drop_off_centre(): void
    {
        [$vendor, , , $sub] = $this->paidThroughCheckout();
        $centre = ShipmentProvider::create(['name' => 'Awolowo Drop-off', 'type' => 'drop_off', 'city' => 'Ikoyi', 'state' => 'Lagos']);
        $closed = ShipmentProvider::create(['name' => 'Closed', 'type' => 'drop_off', 'is_active' => false]);
        $headers = $this->authHeaders($vendor);

        $this->withHeaders($headers)->getJson('/api/v1/vendor/shipment-providers')->assertOk()->assertJsonCount(1, 'data');
        $this->withHeaders($headers)->postJson("/api/v1/vendor/orders/{$sub->id}/package", [])->assertStatus(422);
        $this->withHeaders($headers)->postJson("/api/v1/vendor/orders/{$sub->id}/package", ['shipment_provider_id' => $closed->id])->assertStatus(422);
        $this->withHeaders($headers)->postJson("/api/v1/vendor/orders/{$sub->id}/package", ['shipment_provider_id' => $centre->id])
            ->assertOk()
            ->assertJsonPath('data.shipping_method', 'drop_off')
            ->assertJsonPath('data.origin.name', 'Awolowo Drop-off');
    }

    // --- Shipping reference -------------------------------------------------------------

    public function test_shipping_requires_a_courier_and_tracking_reference(): void
    {
        [$vendor, , , $sub] = $this->paidThroughCheckout();
        $headers = $this->authHeaders($vendor);
        $this->withHeaders($headers)->postJson("/api/v1/vendor/orders/{$sub->id}/ship", ['carrier' => 'GIG', 'tracking_number' => 'X1'])
            ->assertStatus(422); // no package yet
        $this->withHeaders($headers)->postJson("/api/v1/vendor/orders/{$sub->id}/package", ['shipping_method' => 'seller_courier'])->assertOk();
        $this->withHeaders($headers)->postJson("/api/v1/vendor/orders/{$sub->id}/ship", ['carrier' => 'GIG'])->assertStatus(422);
        $this->withHeaders($headers)->putJson("/api/v1/vendor/orders/{$sub->id}", ['status' => 'shipped'])->assertStatus(422);

        $this->withHeaders($headers)->postJson("/api/v1/vendor/orders/{$sub->id}/ship", ['carrier' => 'GIG', 'tracking_number' => 'GIG-1', 'proof_url' => '/storage/uploads/w.jpg'])
            ->assertOk()
            ->assertJsonPath('data.status', 'shipped')
            ->assertJsonPath('data.shipping_carrier', 'GIG')
            ->assertJsonPath('data.tracking_number', 'GIG-1');
        $this->assertNotNull($sub->fresh()->shipped_at);
    }

    // --- Scanning ---------------------------------------------------------------------

    public function test_scanning_the_label_ships_and_confirms_delivery_by_role(): void
    {
        [$vendor, $store, $buyer, $sub] = $this->paidThroughCheckout();
        $this->withHeaders($this->authHeaders($vendor))
            ->postJson("/api/v1/vendor/orders/{$sub->id}/package", ['shipping_method' => 'seller_courier'])->assertOk();
        $token = $sub->fresh()->label_token;
        $stranger = $this->makeUser();

        // Public lookup reveals no personal details.
        $this->flushHeaders();
        $public = $this->getJson("/api/v1/shipments/{$token}")->assertOk()
            ->assertJsonPath('data.status', 'ready_to_ship')
            ->assertJsonPath('data.actions', [])
            ->assertJsonPath('data.destination.city', 'Lekki')
            ->getContent();
        $this->assertStringNotContainsString('08012345678', $public);
        $this->assertStringNotContainsString('Admiralty', $public);
        $this->getJson('/api/v1/shipments/'.str_repeat('x', 40))->assertNotFound();

        $this->flushHeaders()->postJson("/api/v1/shipments/{$token}/scan", ['action' => 'ship'])->assertUnauthorized();
        $this->withHeaders($this->authHeaders($stranger))->postJson("/api/v1/shipments/{$token}/scan", ['action' => 'ship'])->assertForbidden();
        $this->withHeaders($this->authHeaders($buyer))->postJson("/api/v1/shipments/{$token}/scan", ['action' => 'deliver'])->assertStatus(422);

        // The QR is for the customer; the seller ships by scanning the barcode (package code).
        $this->withHeaders($this->authHeaders($vendor))->getJson("/api/v1/shipments/{$token}")
            ->assertJsonPath('data.viewer_role', 'seller')->assertJsonPath('data.actions', []);
        $this->withHeaders($this->authHeaders($vendor))->postJson("/api/v1/shipments/{$token}/scan", ['action' => 'ship', 'carrier' => 'GIG', 'tracking_number' => 'GIG-55'])->assertStatus(422);
        $code = $sub->fresh()->package_code;
        $this->withHeaders($this->authHeaders($vendor))->postJson('/api/v1/vendor/scan', ['code' => strtolower($code)])
            ->assertOk()->assertJsonPath('needs_reference', true)->assertJsonPath('data.status', 'ready_to_ship');
        $this->withHeaders($this->authHeaders($vendor))
            ->postJson('/api/v1/vendor/scan', ['code' => $code, 'carrier' => 'GIG', 'tracking_number' => 'GIG-55'])
            ->assertOk()->assertJsonPath('data.status', 'shipped');
        $this->withHeaders($this->authHeaders($vendor))->postJson("/api/v1/shipments/{$token}/scan", ['action' => 'deliver'])->assertStatus(422);

        $this->assertSame(0.0, app(StatementService::class)->pending($store)); // still in escrow

        $this->withHeaders($this->authHeaders($buyer))
            ->postJson("/api/v1/shipments/{$token}/scan", ['action' => 'deliver'])
            ->assertOk()->assertJsonPath('data.status', 'delivered');

        $sub->refresh();
        $this->assertSame('buyer', $sub->delivery_confirmed_by);
        $this->assertSame((float) $sub->vendor_earning, app(StatementService::class)->pending($store));
        $this->assertSame('delivered', $sub->order->fresh()->status);

        $tx = $this->withHeaders($this->authHeaders($vendor))->getJson('/api/v1/vendor/transactions')->assertOk();
        $this->assertSame(['sale', 'commission'], collect($tx->json('data'))->pluck('type')->sort()->values()->reverse()->values()->all());
        $this->assertEquals((float) $sub->vendor_earning, $tx->json('meta.balance'));
    }

    public function test_admin_scan_can_record_a_failed_attempt_and_reship(): void
    {
        [$vendor, $store, , $sub] = $this->paidThroughCheckout();
        $this->packAndShip($vendor, $sub);
        $token = $sub->fresh()->label_token;
        $admin = $this->makeAdmin();

        $this->withHeaders($this->authHeaders($admin))->postJson("/api/v1/shipments/{$token}/scan", ['action' => 'fail', 'reason' => 'Customer unreachable'])
            ->assertOk()->assertJsonPath('data.status', 'delivery_failed');
        $sub->refresh();
        $this->assertSame(1, $sub->delivery_attempts);
        $this->assertSame('Customer unreachable', $sub->delivery_failure_reason);

        $this->withHeaders($this->authHeaders($vendor))
            ->postJson("/api/v1/vendor/orders/{$sub->id}/ship", ['carrier' => 'GIG', 'tracking_number' => 'GIG-778'])
            ->assertOk()->assertJsonPath('data.status', 'shipped');
        $this->withHeaders($this->authHeaders($admin))->postJson("/api/v1/shipments/{$token}/scan", ['action' => 'deliver'])
            ->assertOk()->assertJsonPath('data.status', 'delivered');
        $this->assertSame('admin', $sub->fresh()->delivery_confirmed_by);
    }

    public function test_failed_delivery_returned_to_seller_restocks_refunds_and_keeps_shipping_fee(): void
    {
        [$vendor, $store] = $this->makeVendor(['shipping_fee' => 2500]);
        $buyer = $this->makeUser();
        $product = $this->makeProduct($store, null, ['price' => 10000, 'stock' => 5]);
        $reference = $this->checkout($buyer, [['product_id' => $product->id, 'quantity' => 1]])->json('data.reference');
        $this->postJson('/api/v1/webhooks/paystack', ['event' => 'charge.success', 'data' => ['reference' => $reference]])->assertOk();
        $sub = SubOrder::firstOrFail();
        $this->assertSame(4, $product->fresh()->stock);

        $this->packAndShip($vendor, $sub);
        $this->withHeaders($this->authHeaders($vendor))
            ->postJson("/api/v1/vendor/orders/{$sub->id}/delivery-failed", ['reason' => 'Address not found'])
            ->assertOk()->assertJsonPath('data.status', 'delivery_failed');
        $this->withHeaders($this->authHeaders($this->makeAdmin()))
            ->putJson("/api/v1/admin/sub-orders/{$sub->id}", ['status' => 'returned'])->assertOk();

        $sub->refresh();
        $this->assertSame('returned', $sub->status);
        $this->assertSame('pending', $sub->refund_status);
        $this->assertSame(10000.0, $sub->refund_amount); // shipping (2,500) kept to cover the return trip
        $this->assertSame(5, $product->fresh()->stock);
        $this->assertSame(2500.0, app(StatementService::class)->pending($store));
    }

    public function test_auto_confirm_delivers_stale_shipments_without_disputes(): void
    {
        [$vendor, $store, , $sub] = $this->paidThroughCheckout();
        $this->packAndShip($vendor, $sub);
        $fresh = $this->paidSubOrder($this->makeUser(), $this->makeProduct($store), ['status' => 'shipped', 'shipped_at' => now()->subDay()]);
        $sub->update(['shipped_at' => now()->subDays(8)]);

        $this->artisan('orders:auto-confirm-delivery')->assertExitCode(0);
        $this->assertSame('delivered', $sub->fresh()->status);
        $this->assertSame('auto', $sub->fresh()->delivery_confirmed_by);
        $this->assertSame('shipped', $fresh->fresh()->status);

        Setting::updateOrCreate(['key' => 'auto_confirm_days'], ['value' => '1']);
        $fresh->update(['shipped_at' => now()->subDays(2)]);
        $this->artisan('orders:auto-confirm-delivery')->assertExitCode(0);
        $this->assertSame('delivered', $fresh->fresh()->status);
    }

    public function test_buyer_can_confirm_receipt_only_for_their_shipped_packages(): void
    {
        [$vendor, , $buyer, $sub] = $this->paidThroughCheckout();
        $url = "/api/v1/account/orders/{$sub->order_id}/sub-orders/{$sub->id}/confirm-received";

        $this->withHeaders($this->authHeaders($buyer))->postJson($url)->assertStatus(422);
        $this->withHeaders($this->authHeaders($buyer))->getJson("/api/v1/account/orders/{$sub->order_id}")
            ->assertJsonPath('data.sub_orders.0.can_confirm_received', false);

        $this->packAndShip($vendor, $sub);
        $this->withHeaders($this->authHeaders($buyer))->getJson("/api/v1/account/orders/{$sub->order_id}")
            ->assertJsonPath('data.sub_orders.0.can_confirm_received', true)
            ->assertJsonPath('data.sub_orders.0.shipping_carrier', 'GIG Logistics');
        $this->withHeaders($this->authHeaders($this->makeUser()))->postJson($url)->assertNotFound();
        $this->withHeaders($this->authHeaders($buyer))->postJson($url)->assertOk()->assertJsonPath('data.status', 'delivered');
    }

    // --- Per-product shipping fee -----------------------------------------------------------

    public function test_package_shipping_is_the_highest_product_estimate_with_store_fallback(): void
    {
        [$vendor, $store] = $this->makeVendor(['shipping_fee' => 2000]);
        $light = $this->makeProduct($store, null, ['price' => 5000, 'shipping_fee' => 1500]);
        $heavy = $this->makeProduct($store, null, ['price' => 8000, 'shipping_fee' => 6000]);
        $plain = $this->makeProduct($store, null, ['price' => 3000]);
        $buyer = $this->makeUser();

        $quote = $this->postJson('/api/v1/cart/quote', ['items' => [
            ['product_id' => $light->id, 'quantity' => 1],
            ['product_id' => $heavy->id, 'quantity' => 2],
        ]])->assertOk();
        $quote->assertJsonPath('data.shipping_total', 6000);

        $this->postJson('/api/v1/cart/quote', ['items' => [['product_id' => $plain->id, 'quantity' => 1]]])
            ->assertJsonPath('data.shipping_total', 2000);
        $this->postJson('/api/v1/cart/quote', ['items' => [['product_id' => $light->id, 'quantity' => 1]]])
            ->assertJsonPath('data.shipping_total', 1500);

        $this->checkout($buyer, [['product_id' => $light->id, 'quantity' => 1], ['product_id' => $heavy->id, 'quantity' => 1]])->assertOk();
        $order = Order::latest('id')->first();
        $this->assertSame(6000.0, (float) $order->shipping_total);
        $this->assertSame(19000.0, (float) $order->total);
        $this->assertSame(6000.0, (float) $order->subOrders()->first()->shipping_fee);
    }

    public function test_vendor_sets_a_product_shipping_fee_without_re_moderation(): void
    {
        [$vendor, $store] = $this->makeVendor();
        $product = $this->makeProduct($store);
        $this->withHeaders($this->authHeaders($vendor))
            ->putJson("/api/v1/vendor/products/{$product->id}", ['shipping_fee' => 3500])
            ->assertOk();
        $this->assertSame(3500.0, (float) $product->fresh()->shipping_fee);
        $this->assertSame('published', $product->fresh()->status);
        $this->getJson('/api/v1/products/'.$product->slug)->assertJsonPath('data.shipping_fee', '3500.00');
    }

    public function test_clawback_after_payout_keeps_the_shipping_fee(): void
    {
        [, $store] = $this->makeVendor();
        $product = $this->makeProduct($store, null, ['price' => 10000]);
        $sub = $this->paidSubOrder($this->makeUser(), $product, [
            'status' => 'delivered', 'delivered_at' => now(), 'shipped_at' => now(),
            'shipping_fee' => 2000, 'total' => 12000, 'vendor_earning' => 12000,
        ]);
        app(StatementService::class)->closeStore($store);
        app(OrderService::class)->transition($sub->fresh(), 'returned', 'admin');

        $this->assertSame(-10000.0, app(StatementService::class)->pending($store));
    }

    // --- Pay on delivery ------------------------------------------------------------------

    public function test_pay_on_delivery_requires_every_seller_to_offer_it(): void
    {
        [, $codStore] = $this->makeVendor(['accepts_pay_on_delivery' => true, 'name' => 'Cash Studio']);
        [, $prepaidStore] = $this->makeVendor(['name' => 'Prepaid Studio']);
        $a = $this->makeProduct($codStore, null, ['price' => 5000]);
        $b = $this->makeProduct($prepaidStore, null, ['price' => 5000, 'stock' => 3]);
        $buyer = $this->makeUser();

        $this->postJson('/api/v1/cart/quote', ['items' => [['product_id' => $a->id, 'quantity' => 1], ['product_id' => $b->id, 'quantity' => 1]]])
            ->assertJsonPath('data.pay_on_delivery.available', false)
            ->assertJsonPath('data.pay_on_delivery.blocking_stores', ['Prepaid Studio']);
        $this->postJson('/api/v1/cart/quote', ['items' => [['product_id' => $a->id, 'quantity' => 1]]])
            ->assertJsonPath('data.pay_on_delivery.available', true);

        $this->checkout($buyer, [['product_id' => $a->id, 'quantity' => 1], ['product_id' => $b->id, 'quantity' => 1]], ['payment_method' => 'pay_on_delivery'])
            ->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $this->assertSame(0, Order::count());
        $this->assertSame(3, $b->fresh()->stock); // rolled back

        Setting::updateOrCreate(['key' => 'pay_on_delivery_enabled'], ['value' => '0']);
        $this->checkout($buyer, [['product_id' => $a->id, 'quantity' => 1]], ['payment_method' => 'pay_on_delivery'])->assertStatus(422);
    }

    public function test_pay_on_delivery_order_flows_to_seller_and_nets_commission(): void
    {
        $this->withCommission(10);
        [$vendor, $store] = $this->makeVendor(['accepts_pay_on_delivery' => true, 'shipping_fee' => 2000]);
        $buyer = $this->makeUser();
        $product = $this->makeProduct($store, null, ['price' => 10000, 'stock' => 4]);

        $res = $this->checkout($buyer, [['product_id' => $product->id, 'quantity' => 1]], ['payment_method' => 'pay_on_delivery'])
            ->assertOk()
            ->assertJsonPath('data.payment_method', 'pay_on_delivery')
            ->assertJsonPath('data.authorization_url', null);
        $order = Order::findOrFail($res->json('data.order.id'));
        $sub = $order->subOrders()->first();

        $this->assertSame('cod_pending', $order->payment_status);
        $this->assertSame('pay_on_delivery', $order->payment_method);
        $this->assertSame('processing', $order->status);
        $this->assertSame('paid', $sub->status);
        $this->assertSame(12000.0, (float) $sub->cod_amount);
        $this->assertSame('cod', Payment::where('order_id', $order->id)->value('provider'));
        $this->assertSame(3, $product->fresh()->stock);
        $this->assertSame(1, $product->fresh()->sold_count);

        // Never expired like an abandoned card checkout.
        $order->forceFill(['created_at' => now()->subHours(3)])->save();
        $this->assertSame(0, app(OrderService::class)->expireStalePending(30));

        // The seller sees it and the label says how much to collect.
        $this->withHeaders($this->authHeaders($vendor))->getJson('/api/v1/vendor/orders')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order.payment_method', 'pay_on_delivery');
        $this->withHeaders($this->authHeaders($vendor))
            ->postJson("/api/v1/vendor/orders/{$sub->id}/package", ['shipping_method' => 'seller_courier'])
            ->assertJsonPath('data.payment_type', 'pay_on_delivery')
            ->assertJsonPath('data.amount_to_collect', 12000);
        $this->withHeaders($this->authHeaders($vendor))
            ->postJson("/api/v1/vendor/orders/{$sub->id}/ship", ['carrier' => 'Own rider', 'tracking_number' => 'RIDER-1'])->assertOk();

        $this->withHeaders($this->authHeaders($buyer))
            ->postJson("/api/v1/account/orders/{$order->id}/sub-orders/{$sub->id}/confirm-received")->assertOk();

        $sub->refresh();
        $this->assertSame(12000.0, (float) $sub->cod_collected);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('success', Payment::where('order_id', $order->id)->value('status'));
        // Seller holds ₦12,000 cash; Atelier's ₦1,000 commission is owed.
        $this->assertSame(-1000.0, app(StatementService::class)->pending($store));
        $this->assertNull(app(StatementService::class)->closeStore($store)); // carried forward, no negative payout
    }

    public function test_customer_can_cancel_a_pay_on_delivery_order_without_a_refund(): void
    {
        [, $store] = $this->makeVendor(['accepts_pay_on_delivery' => true]);
        $buyer = $this->makeUser();
        $product = $this->makeProduct($store, null, ['price' => 5000, 'stock' => 2]);
        $order = Order::findOrFail($this->checkout($buyer, [['product_id' => $product->id, 'quantity' => 1]], ['payment_method' => 'pay_on_delivery'])->json('data.order.id'));
        $sub = $order->subOrders()->first();

        $this->withHeaders($this->authHeaders($buyer))
            ->postJson("/api/v1/account/orders/{$order->id}/sub-orders/{$sub->id}/cancel", ['reason' => 'Changed my mind'])
            ->assertOk()->assertJsonPath('data.refund_status', null);
        $this->assertSame(2, $product->fresh()->stock);
        $this->assertSame(0, $product->fresh()->sold_count);
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_seller_toggles_pay_on_delivery_in_settings(): void
    {
        [$vendor, $store] = $this->makeVendor();
        $this->withHeaders($this->authHeaders($vendor))->putJson('/api/v1/vendor/settings', ['accepts_pay_on_delivery' => true])
            ->assertOk()->assertJsonPath('data.accepts_pay_on_delivery', true);
        $this->getJson('/api/v1/stores/'.$store->slug)->assertJsonPath('data.accepts_pay_on_delivery', true);
    }

    public function test_admin_manages_shipment_providers_and_fulfilment_settings(): void
    {
        $admin = $this->makeAdmin();
        $h = $this->authHeaders($admin);
        $id = $this->withHeaders($h)->postJson('/api/v1/admin/shipment-providers', ['name' => 'Ikeja Hub', 'type' => 'drop_off', 'state' => 'Lagos'])
            ->assertCreated()->json('data.id');
        $this->withHeaders($h)->putJson("/api/v1/admin/shipment-providers/{$id}", ['opening_hours' => '9–5'])->assertOk()->assertJsonPath('data.opening_hours', '9–5');
        $this->withHeaders($h)->putJson('/api/v1/admin/settings', ['pay_on_delivery_enabled' => false, 'auto_confirm_days' => 5])
            ->assertOk()->assertJsonPath('data.pay_on_delivery_enabled', false)->assertJsonPath('data.auto_confirm_days', 5);
        $this->withHeaders($h)->deleteJson("/api/v1/admin/shipment-providers/{$id}")->assertOk();
        $this->assertSame(0, ShipmentProvider::count());

        [$vendor] = $this->makeVendor();
        $this->withHeaders($this->authHeaders($vendor))->getJson('/api/v1/admin/shipment-providers')->assertForbidden();
    }
}
