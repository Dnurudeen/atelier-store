<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor Center fulfilment: per-product shipping estimates, pay-on-delivery,
 * packages with scannable labels, shipping references and delivery confirmation.
 *
 * Every column is nullable or defaulted so existing rows keep today's behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipment_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type', 20)->default('drop_off'); // drop_off|courier
            $table->string('address')->nullable();
            $table->string('city', 120)->nullable();
            $table->string('state', 120)->nullable();
            $table->string('opening_hours')->nullable();
            $table->boolean('supports_pay_on_delivery')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('products', function (Blueprint $table) {
            // Seller's shipping estimate for this item; null falls back to the store's flat fee.
            $table->decimal('shipping_fee', 12, 2)->nullable()->after('price');
        });

        Schema::table('stores', function (Blueprint $table) {
            $table->boolean('accepts_pay_on_delivery')->default(false)->after('shipping_fee');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_method', 30)->default('prepaid')->after('payment_status'); // prepaid|pay_on_delivery
        });

        Schema::table('sub_orders', function (Blueprint $table) {
            $table->timestamp('ready_to_ship_at')->nullable()->after('tracking_number');
            $table->string('package_code', 60)->nullable()->unique()->after('ready_to_ship_at');
            $table->string('label_token', 64)->nullable()->unique()->after('package_code');
            $table->foreignId('shipment_provider_id')->nullable()->after('label_token')->constrained('shipment_providers')->nullOnDelete();
            $table->string('shipping_method', 30)->nullable()->after('shipment_provider_id'); // drop_off|seller_courier
            $table->string('shipping_carrier', 120)->nullable()->after('shipping_method');
            $table->string('shipping_proof_url', 500)->nullable()->after('shipping_carrier');
            $table->timestamp('delivery_failed_at')->nullable()->after('delivered_at');
            $table->unsignedInteger('delivery_attempts')->default(0)->after('delivery_failed_at');
            $table->string('delivery_failure_reason')->nullable()->after('delivery_attempts');
            $table->string('delivery_confirmed_by', 20)->nullable()->after('delivery_failure_reason'); // buyer|admin|auto
            $table->decimal('cod_amount', 12, 2)->default(0)->after('vendor_earning');
            $table->decimal('cod_collected', 12, 2)->default(0)->after('cod_amount');
        });
    }

    public function down(): void
    {
        Schema::table('sub_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shipment_provider_id');
            $table->dropUnique(['package_code']);
            $table->dropUnique(['label_token']);
            $table->dropColumn([
                'ready_to_ship_at', 'package_code', 'label_token', 'shipping_method', 'shipping_carrier',
                'shipping_proof_url', 'delivery_failed_at', 'delivery_attempts', 'delivery_failure_reason',
                'delivery_confirmed_by', 'cod_amount', 'cod_collected',
            ]);
        });
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('payment_method'));
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('accepts_pay_on_delivery'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('shipping_fee'));
        Schema::dropIfExists('shipment_providers');
    }
};
