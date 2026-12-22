<?php

namespace Tests\Feature;

use App\Models\AdminAction;
use App\Models\InboxNotification;
use App\Models\Order;
use App\Models\SellerVerification;
use App\Models\Store;
use App\Models\SubOrder;
use App\Services\OrderService;
use App\Services\SellerVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesMarketplaceData;
use Tests\TestCase;

/**
 * Owner feedback (Dec 2026): upload failures, seller verification + admin Verify tool,
 * holiday mode, and barcode (ship) vs QR (deliver) scanning.
 */
class OwnerFeedbackTest extends TestCase
{
    use CreatesMarketplaceData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        Cache::flush();
        config(['services.paystack.secret' => null, 'services.dojah.app_id' => null, 'services.dojah.secret' => null]);
    }

    private function uploadVerificationFile($vendor, string $name = 'id.jpg'): string
    {
        return $this->withHeaders($this->authHeaders($vendor))
            ->post('/api/v1/uploads', ['file' => UploadedFile::fake()->image($name, 1200, 800), 'purpose' => 'verification'], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.url', null)
            ->json('data.path');
    }

    private function submitDocuments($vendor, array $overrides = [])
    {
        return $this->withHeaders($this->authHeaders($vendor))->postJson('/api/v1/vendor/verification', array_merge([
            'nin' => '12345678901',
            'id_document_type' => 'nin_slip',
            'id_document_path' => $this->uploadVerificationFile($vendor),
        ], $overrides));
    }

    // --- 1. Uploads -------------------------------------------------------------------------

    public function test_large_phone_photo_is_accepted_and_downscaled(): void
    {
        [$vendor] = $this->makeVendor(['status' => 'pending']);
        $res = $this->withHeaders($this->authHeaders($vendor))
            ->post('/api/v1/uploads', ['file' => UploadedFile::fake()->image('logo.jpg', 2400, 1600), 'purpose' => 'store'], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertSame(1600, $res->json('data.width'));
        Storage::disk('public')->assertExists($res->json('data.path'));
    }

    public function test_upload_rejected_by_php_gets_a_clear_message(): void
    {
        [$vendor] = $this->makeVendor();
        // UPLOAD_ERR_INI_SIZE: what PHP reports when upload_max_filesize is exceeded.
        $tooBig = new UploadedFile(UploadedFile::fake()->image('big.jpg', 300, 300)->getPathname(), 'big.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);

        $this->withHeaders($this->authHeaders($vendor))
            ->post('/api/v1/uploads', ['file' => $tooBig, 'purpose' => 'store'], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'This image is too large for the server. Try a smaller photo (under 2 MB).');
    }

    public function test_verification_documents_are_private(): void
    {
        [$vendor] = $this->makeVendor(['status' => 'pending']);
        $path = $this->uploadVerificationFile($vendor);

        $this->assertStringStartsWith('verifications/'.$vendor->id.'/', $path);
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);

        $customer = $this->makeUser();
        $this->withHeaders($this->authHeaders($customer))
            ->post('/api/v1/uploads', ['file' => UploadedFile::fake()->image('x.jpg', 400, 400), 'purpose' => 'verification'], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    // --- 2. Seller verification -------------------------------------------------------------

    public function test_pending_seller_submits_documents_and_numbers_are_encrypted_and_masked(): void
    {
        [$vendor, $store] = $this->makeVendor(['status' => 'pending']);
        $admin = $this->makeAdmin();

        $this->withHeaders($this->authHeaders($vendor))->getJson('/api/v1/vendor/verification')
            ->assertOk()->assertJsonPath('data', null)->assertJsonPath('store_status', 'pending');

        $res = $this->submitDocuments($vendor, [
            'bvn' => '22222222222',
            'cac_number' => 'rc 1234567',
            'cac_document_path' => $this->uploadVerificationFile($vendor, 'cac.jpg'),
        ])->assertOk()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.nin_masked', '*******8901')
            ->assertJsonPath('data.cac_number', 'RC1234567')
            ->assertJsonPath('data.has_cac_document', true);

        $body = $res->getContent();
        $this->assertStringNotContainsString('12345678901', $body);
        $this->assertStringNotContainsString('22222222222', $body);
        $this->assertStringNotContainsString('verifications/', $body);

        $raw = DB::table('seller_verifications')->where('store_id', $store->id)->first();
        $this->assertNotSame('12345678901', $raw->nin);
        $this->assertSame('12345678901', SellerVerification::first()->nin);
        $this->assertNotNull($raw->nin_hash);

        $this->assertTrue(InboxNotification::where('user_id', $admin->id)->where('title', 'Seller documents to review')->exists());

        $this->withHeaders($this->authHeaders($vendor))->get('/api/v1/vendor/verification/file/id')->assertOk();
    }

    public function test_verification_validation(): void
    {
        [$vendor] = $this->makeVendor(['status' => 'pending']);
        $h = $this->authHeaders($vendor);

        $this->withHeaders($h)->postJson('/api/v1/vendor/verification', ['id_document_type' => 'nin_slip', 'id_document_path' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['nin', 'bvn']);
        $this->withHeaders($h)->postJson('/api/v1/vendor/verification', ['nin' => '123', 'id_document_type' => 'passport'])
            ->assertStatus(422)->assertJsonValidationErrors(['nin', 'id_document_path']);
        $this->withHeaders($h)->postJson('/api/v1/vendor/verification', ['bvn' => '22222222222', 'id_document_type' => 'passport', 'cac_number' => 'hello'])
            ->assertStatus(422)->assertJsonValidationErrors(['cac_number']);

        // A document path from another user (or invented) is refused.
        [$other] = $this->makeVendor(['status' => 'pending']);
        $foreign = $this->uploadVerificationFile($other);
        $this->withHeaders($h)->postJson('/api/v1/vendor/verification', ['nin' => '12345678901', 'id_document_type' => 'nin_slip', 'id_document_path' => $foreign])
            ->assertStatus(422)->assertJsonValidationErrors(['id_document_path']);
        $this->withHeaders($h)->postJson('/api/v1/vendor/verification', ['nin' => '12345678901', 'id_document_type' => 'nin_slip', 'id_document_path' => 'verifications/'.$vendor->id.'/../../.env'])
            ->assertStatus(422);
    }

    public function test_admin_approval_requires_documents_and_updates_verification(): void
    {
        [$vendor, $store] = $this->makeVendor(['status' => 'pending']);
        $admin = $this->makeAdmin();
        $ah = $this->authHeaders($admin);

        $this->withHeaders($ah)->putJson("/api/v1/admin/vendors/{$store->id}", ['status' => 'approved'])->assertStatus(422);
        $this->withHeaders($ah)->getJson('/api/v1/admin/vendors?documents=none')->assertJsonCount(1, 'data');

        $this->submitDocuments($vendor)->assertOk();
        $this->withHeaders($ah)->getJson('/api/v1/admin/vendors?documents=submitted')->assertJsonCount(1, 'data');

        // Reject with reason → seller sees it, resubmits → store back in the queue.
        $this->withHeaders($ah)->putJson("/api/v1/admin/vendors/{$store->id}", ['status' => 'rejected', 'reason' => 'ID photo is blurry'])->assertOk();
        $this->withHeaders($this->authHeaders($vendor))->getJson('/api/v1/vendor/verification')
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_reason', 'ID photo is blurry');
        $this->submitDocuments($vendor)->assertOk();
        $this->assertSame('pending', $store->fresh()->status);

        $this->withHeaders($ah)->putJson("/api/v1/admin/vendors/{$store->id}", ['status' => 'approved'])
            ->assertOk()->assertJsonPath('data.verification.status', 'approved');
        $this->assertSame($admin->id, SellerVerification::first()->reviewed_by);

        // Approved documents can't be silently swapped.
        $this->submitDocuments($vendor)->assertStatus(422);
    }

    public function test_existing_approved_store_is_not_blocked_and_suspension_can_be_lifted(): void
    {
        [$vendor, $store] = $this->makeVendor();
        $admin = $this->makeAdmin();
        $this->withHeaders($this->authHeaders($vendor))->postJson('/api/v1/vendor/products', [
            'name' => 'Woven basket', 'price' => 5000, 'stock' => 3, 'category_id' => $this->makeCategory()->id, 'status' => 'draft',
        ])->assertCreated();

        $this->withHeaders($this->authHeaders($admin))->putJson("/api/v1/admin/vendors/{$store->id}", ['status' => 'suspended', 'reason' => 'Check'])->assertOk();
        $this->withHeaders($this->authHeaders($admin))->putJson("/api/v1/admin/vendors/{$store->id}", ['status' => 'approved'])->assertOk();
    }

    public function test_admin_views_reveals_and_streams_documents_with_audit_and_others_cannot(): void
    {
        [$vendor, $store] = $this->makeVendor(['status' => 'pending']);
        $this->submitDocuments($vendor);
        $admin = $this->makeAdmin();
        $ah = $this->authHeaders($admin);

        $detail = $this->withHeaders($ah)->getJson("/api/v1/admin/vendors/{$store->id}")->assertOk()
            ->assertJsonPath('data.store.verification.nin_masked', '*******8901');
        $this->assertStringNotContainsString('12345678901', $detail->getContent());

        $this->withHeaders($ah)->postJson("/api/v1/admin/vendors/{$store->id}/verification/reveal")->assertOk()->assertJsonPath('data.nin', '12345678901');
        $this->withHeaders($ah)->get("/api/v1/admin/vendors/{$store->id}/verification/id")->assertOk();
        $this->withHeaders($ah)->get("/api/v1/admin/vendors/{$store->id}/verification/cac")->assertNotFound();

        $this->assertTrue(AdminAction::where('action', 'vendor.verification_revealed')->exists());
        $this->assertTrue(AdminAction::where('action', 'vendor.verification_viewed')->exists());

        [$otherVendor] = $this->makeVendor();
        $this->withHeaders($this->authHeaders($otherVendor))->get("/api/v1/admin/vendors/{$store->id}/verification/id")->assertForbidden();
        $this->withHeaders($this->authHeaders($otherVendor))->postJson("/api/v1/admin/vendors/{$store->id}/verify")->assertForbidden();
    }

    // --- 2b. Admin Verify tool ---------------------------------------------------------------

    private function verifiableStore(array $store = []): array
    {
        [$vendor, $s] = $this->makeVendor(array_merge([
            'status' => 'pending', 'bank_name' => 'Guaranty Trust Bank (GTBank)', 'account_number' => '0123456789', 'account_name' => 'Ada Okafor',
        ], $store), ['name' => 'Ada Okafor']);
        $this->submitDocuments($vendor, ['cac_number' => 'BN1234567']);

        return [$vendor, $s];
    }

    public function test_verify_runs_free_checks_with_paystack_and_saves_the_report(): void
    {
        config(['services.paystack.secret' => 'sk_test_x']);
        Http::fake([
            'api.paystack.co/bank?*' => Http::response(['status' => true, 'data' => [
                ['name' => 'Access Bank', 'code' => '044'],
                ['name' => 'Guaranty Trust Bank', 'code' => '058'],
            ]]),
            'api.paystack.co/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_name' => 'OKAFOR ADA CHIOMA', 'account_number' => '0123456789']]),
        ]);
        [, $store] = $this->verifiableStore();
        $admin = $this->makeAdmin();

        $res = $this->withHeaders($this->authHeaders($admin))->postJson("/api/v1/admin/vendors/{$store->id}/verify")->assertOk()
            ->assertJsonPath('data.checks.bank.status', 'pass')
            ->assertJsonPath('data.checks.bank.account_name', 'OKAFOR ADA CHIOMA')
            ->assertJsonPath('data.checks.duplicates.status', 'pass')
            ->assertJsonPath('data.checks.formats.status', 'pass')
            ->assertJsonPath('data.checks.identity.status', 'skipped')
            ->assertJsonPath('data.checks.cac.status', 'warn')
            ->assertJsonPath('data.verdict', 'review');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'bank/resolve') && str_contains($r->url(), 'bank_code=058'));
        $this->assertSame('review', SellerVerification::first()->verification_report['verdict']);
        $this->assertSame($admin->id, SellerVerification::first()->verified_by);
        $this->assertTrue(AdminAction::where('action', 'vendor.verification_checked')->exists());
        $this->assertNotNull($res->json('data.ran_at'));
    }

    public function test_verify_flags_name_mismatch_missing_account_and_unknown_bank(): void
    {
        config(['services.paystack.secret' => 'sk_test_x']);
        Http::fake([
            'api.paystack.co/bank?*' => Http::response(['status' => true, 'data' => [['name' => 'Guaranty Trust Bank', 'code' => '058']]]),
            'api.paystack.co/bank/resolve*' => Http::sequence()
                ->push(['status' => true, 'data' => ['account_name' => 'JOHN BELLO', 'account_number' => '0123456789']])
                ->push(['status' => false, 'message' => 'Could not resolve account name'], 422),
        ]);
        [, $store] = $this->verifiableStore();
        $admin = $this->makeAdmin();
        $h = $this->authHeaders($admin);

        $this->withHeaders($h)->postJson("/api/v1/admin/vendors/{$store->id}/verify")->assertJsonPath('data.checks.bank.status', 'fail')->assertJsonPath('data.verdict', 'needs_attention');
        $this->withHeaders($h)->postJson("/api/v1/admin/vendors/{$store->id}/verify")->assertJsonPath('data.checks.bank.status', 'fail');

        $store->update(['bank_name' => 'Unknown Savings Bank']);
        $this->withHeaders($h)->postJson("/api/v1/admin/vendors/{$store->id}/verify")->assertJsonPath('data.checks.bank.status', 'warn');
    }

    public function test_verify_without_paystack_or_when_paystack_is_down(): void
    {
        [, $store] = $this->verifiableStore();
        $h = $this->authHeaders($this->makeAdmin());

        $this->withHeaders($h)->postJson("/api/v1/admin/vendors/{$store->id}/verify")->assertOk()->assertJsonPath('data.checks.bank.status', 'skipped');

        config(['services.paystack.secret' => 'sk_test_x']);
        Http::fake(['api.paystack.co/*' => Http::response(['message' => 'down'], 503)]);
        $this->withHeaders($h)->postJson("/api/v1/admin/vendors/{$store->id}/verify")->assertOk()->assertJsonPath('data.checks.bank.status', 'skipped');
    }

    public function test_verify_detects_duplicate_identity_across_stores(): void
    {
        [, $first] = $this->verifiableStore();
        [, $second] = $this->verifiableStore(['account_number' => '0123456789']);

        $this->withHeaders($this->authHeaders($this->makeAdmin()))->postJson("/api/v1/admin/vendors/{$second->id}/verify")
            ->assertJsonPath('data.checks.duplicates.status', 'fail')
            ->assertJsonPath('data.verdict', 'needs_attention');
        $this->assertStringContainsString($first->name, SellerVerification::where('store_id', $second->id)->first()->verification_report['checks']['duplicates']['detail']);
    }

    public function test_verify_uses_dojah_only_when_configured(): void
    {
        config(['services.dojah.app_id' => 'app', 'services.dojah.secret' => 'sec', 'services.dojah.base_url' => 'https://sandbox.dojah.io']);
        Http::fake(['sandbox.dojah.io/api/v1/kyc/nin*' => Http::response(['entity' => [
            'first_name' => 'Ada', 'last_name' => 'Okafor', 'middle_name' => 'Chioma', 'date_of_birth' => '1990-05-01', 'photo' => 'AAAA',
        ]])]);
        [, $store] = $this->verifiableStore();

        $this->withHeaders($this->authHeaders($this->makeAdmin()))->postJson("/api/v1/admin/vendors/{$store->id}/verify")
            ->assertJsonPath('data.checks.identity.status', 'pass')
            ->assertJsonPath('data.checks.identity.record.full_name', 'Ada Chioma Okafor')
            ->assertJsonPath('data.checks.identity.record.photo', 'data:image/jpeg;base64,AAAA');
        Http::assertSent(fn ($r) => $r->hasHeader('AppId', 'app') && $r->hasHeader('Authorization', 'sec') && str_contains($r->url(), 'nin=12345678901'));
    }

    public function test_verify_compares_text_read_from_the_id_photo(): void
    {
        [, $store] = $this->verifiableStore();
        $h = $this->authHeaders($this->makeAdmin());
        $url = "/api/v1/admin/vendors/{$store->id}/verify";

        $this->withHeaders($h)->postJson($url)->assertJsonPath('data.checks.id_document.status', 'skipped');

        $slip = "FEDERAL REPUBLIC OF NIGERIA\nNATIONAL IDENTIFICATION NUMBER SLIP\nSurname OKAFOR\nFirst Name ADA\nNIN 1234 5678 901";
        $res = $this->withHeaders($h)->postJson($url, ['ocr_text' => $slip])
            ->assertJsonPath('data.checks.id_document.status', 'pass')
            ->assertJsonPath('data.checks.id_document.number_match', true);
        $this->assertStringNotContainsString('12345678901', $res->getContent());

        $this->withHeaders($h)->postJson($url, ['ocr_text' => "NIN 99999999999\nSurname OKAFOR First Name ADA"])
            ->assertJsonPath('data.checks.id_document.status', 'fail')
            ->assertJsonPath('data.verdict', 'needs_attention');

        $this->withHeaders($h)->postJson($url, ['ocr_text' => 'NIN 12345678901 JOHN BELLO'])
            ->assertJsonPath('data.checks.id_document.status', 'warn');
    }

    public function test_verify_needs_documents(): void
    {
        [, $store] = $this->makeVendor(['status' => 'pending']);
        $this->withHeaders($this->authHeaders($this->makeAdmin()))->postJson("/api/v1/admin/vendors/{$store->id}/verify")->assertStatus(422);
    }

    public function test_name_score(): void
    {
        $this->assertSame(1.0, SellerVerificationService::nameScore('OKAFOR ADA CHIOMA', 'Ada Okafor'));
        $this->assertSame(0.5, SellerVerificationService::nameScore('Ada Bello', 'Ada Okafor'));
        $this->assertSame(0.0, SellerVerificationService::nameScore('John Bello', 'Ada Okafor'));
        $this->assertSame(0.0, SellerVerificationService::nameScore(null, 'Ada'));
    }

    // --- 3. Holiday mode -----------------------------------------------------------------------

    public function test_holiday_mode_hides_listings_blocks_buying_and_keeps_pages(): void
    {
        [$vendor, $store] = $this->makeVendor();
        $product = $this->makeProduct($store, null, ['name' => 'Holiday Vase']);
        $buyer = $this->makeUser();
        $h = $this->authHeaders($vendor);

        $this->withHeaders($h)->putJson('/api/v1/vendor/settings', ['holiday_until' => now()->subDay()->toDateString(), 'on_holiday' => true])
            ->assertStatus(422)->assertJsonValidationErrors('holiday_until');
        $this->withHeaders($h)->putJson('/api/v1/vendor/settings', ['on_holiday' => true, 'holiday_until' => now()->addWeek()->toDateString(), 'holiday_message' => 'Back after the festive break'])
            ->assertOk()->assertJsonPath('data.holiday_active', true);

        $this->flushHeaders();
        $this->assertNotContains($product->id, collect($this->getJson('/api/v1/products')->json('data'))->pluck('id'));
        $this->assertSame([], $this->getJson('/api/v1/search?q=Holiday')->json('data.products'));
        $this->getJson('/api/v1/products/'.$product->slug)->assertOk()->assertJsonPath('data.store.holiday_active', true);
        $this->getJson('/api/v1/stores/'.$store->slug)->assertOk();
        $this->assertContains($product->id, collect($this->getJson("/api/v1/stores/{$store->slug}/products")->json('data'))->pluck('id'));

        $this->postJson('/api/v1/cart/quote', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
            ->assertJsonPath('data.lines.0.issue', 'seller_on_holiday')->assertJsonPath('data.total', 0);
        $this->withHeaders($this->authHeaders($buyer))->postJson('/api/v1/checkout', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'shipping_address' => ['full_name' => 'A', 'phone' => '080', 'address_line' => 'x', 'city' => 'Ikeja', 'state' => 'Lagos'],
        ])->assertStatus(422);
        $this->assertSame(10, $product->fresh()->stock);

        // Switching it off clears the dates and the products are buyable again.
        $this->withHeaders($h)->putJson('/api/v1/vendor/settings', ['on_holiday' => false])
            ->assertOk()->assertJsonPath('data.holiday_until', null)->assertJsonPath('data.holiday_active', false);
        $this->flushHeaders();
        $this->assertContains($product->id, collect($this->getJson('/api/v1/products')->json('data'))->pluck('id'));
    }

    public function test_orders_are_still_fulfilled_on_holiday_and_holiday_ends_automatically(): void
    {
        [$vendor, $store] = $this->makeVendor();
        $sub = $this->paidSubOrder($this->makeUser(), $this->makeProduct($store));
        $store->update(['on_holiday' => true, 'holiday_until' => now()->addDays(3)->toDateString()]);

        $this->withHeaders($this->authHeaders($vendor))
            ->postJson("/api/v1/vendor/orders/{$sub->id}/package", ['shipping_method' => 'seller_courier'])->assertOk();

        $store->update(['holiday_until' => now()->subDay()->toDateString()]);
        $this->assertFalse($store->fresh()->isOnHoliday()); // already treated as over
        $this->artisan('orders:expire-pending')->assertExitCode(0);
        $this->assertFalse((bool) $store->fresh()->on_holiday);
        $this->assertNull($store->fresh()->holiday_until);
    }

    // --- 4. Barcode = ship, QR = deliver -------------------------------------------------------

    private function readyPackage(): array
    {
        [$vendor, $store] = $this->makeVendor();
        $buyer = $this->makeUser();
        $sub = $this->paidSubOrder($buyer, $this->makeProduct($store));
        $this->withHeaders($this->authHeaders($vendor))
            ->postJson("/api/v1/vendor/orders/{$sub->id}/package", ['shipping_method' => 'seller_courier'])->assertOk();

        return [$vendor, $buyer, $sub->fresh()];
    }

    public function test_seller_ships_by_scanning_the_barcode(): void
    {
        [$vendor, , $sub] = $this->readyPackage();
        $h = $this->authHeaders($vendor);

        $this->withHeaders($h)->postJson('/api/v1/vendor/scan', ['code' => ' '.strtolower($sub->package_code).' '])
            ->assertOk()->assertJsonPath('needs_reference', true)->assertJsonPath('data.package_code', $sub->package_code)
            ->assertJsonMissingPath('data.ship_to');
        $this->withHeaders($h)->postJson('/api/v1/vendor/scan', ['code' => $sub->package_code, 'carrier' => 'GIG Logistics'])
            ->assertOk()->assertJsonPath('needs_reference', true);
        $this->withHeaders($h)->postJson('/api/v1/vendor/scan', ['code' => $sub->package_code, 'carrier' => 'GIG Logistics', 'tracking_number' => 'GIG-1'])
            ->assertOk()->assertJsonPath('data.status', 'shipped')->assertJsonPath('needs_reference', false);
        $this->withHeaders($h)->postJson('/api/v1/vendor/scan', ['code' => $sub->package_code])
            ->assertStatus(422)->assertJsonPath('message', 'This package is already marked as shipped.');
        $this->assertSame('GIG-1', $sub->fresh()->tracking_number);
    }

    public function test_barcode_of_another_store_or_unknown_code_is_not_found(): void
    {
        [, , $sub] = $this->readyPackage();
        [$other] = $this->makeVendor();
        $this->withHeaders($this->authHeaders($other))->postJson('/api/v1/vendor/scan', ['code' => $sub->package_code])->assertNotFound();
        $this->withHeaders($this->authHeaders($other))->postJson('/api/v1/vendor/scan', ['code' => 'AT-XXX-1-NOPE'])->assertNotFound();
        $this->assertSame('ready_to_ship', $sub->fresh()->status);
    }

    public function test_barcode_before_package_or_after_cancel_explains_why(): void
    {
        [$vendor, $store] = $this->makeVendor();
        $sub = $this->paidSubOrder($this->makeUser(), $this->makeProduct($store), ['status' => 'cancelled', 'package_code' => 'AT-LAG-9-CANCEL']);
        $this->withHeaders($this->authHeaders($vendor))->postJson('/api/v1/vendor/scan', ['code' => 'AT-LAG-9-CANCEL'])
            ->assertStatus(422)->assertJsonPath('message', 'This order was cancelled. Do not ship it.');
    }

    public function test_admin_can_scan_any_barcode_and_qr_is_customer_only(): void
    {
        [$vendor, $buyer, $sub] = $this->readyPackage();
        $admin = $this->makeAdmin();

        $this->withHeaders($this->authHeaders($vendor))->getJson("/api/v1/shipments/{$sub->label_token}")
            ->assertJsonPath('data.viewer_role', 'seller')->assertJsonPath('data.actions', []);
        $this->withHeaders($this->authHeaders($vendor))->postJson("/api/v1/shipments/{$sub->label_token}/scan", ['action' => 'ship', 'carrier' => 'GIG', 'tracking_number' => 'X'])
            ->assertStatus(422);

        $this->withHeaders($this->authHeaders($admin))->postJson('/api/v1/admin/scan', ['code' => $sub->package_code, 'carrier' => 'GIG', 'tracking_number' => 'ADM-1'])
            ->assertOk()->assertJsonPath('data.status', 'shipped');

        $this->withHeaders($this->authHeaders($buyer))->getJson("/api/v1/shipments/{$sub->label_token}")->assertJsonPath('data.actions', ['deliver']);
        $this->withHeaders($this->authHeaders($buyer))->postJson("/api/v1/shipments/{$sub->label_token}/scan", ['action' => 'deliver'])
            ->assertOk()->assertJsonPath('data.status', 'delivered');
    }

    public function test_pending_store_cannot_use_the_barcode_scanner(): void
    {
        [$vendor] = $this->makeVendor(['status' => 'pending']);
        $this->withHeaders($this->authHeaders($vendor))->postJson('/api/v1/vendor/scan', ['code' => 'AT-1'])->assertForbidden();
    }
}
