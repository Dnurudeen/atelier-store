<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seller identity verification (NIN/BVN, ID document, optional CAC) and store holiday mode.
 * Schema-builder only, so it runs the same on SQLite today and MySQL later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique()->constrained()->cascadeOnDelete();
            // Encrypted at rest (Laravel "encrypted" cast); text because ciphertext is long.
            $table->text('nin')->nullable();
            $table->text('bvn')->nullable();
            // Keyed hashes so duplicates across stores can be found without decrypting.
            $table->string('nin_hash', 64)->nullable()->index();
            $table->string('bvn_hash', 64)->nullable()->index();
            $table->string('id_document_type', 30);
            $table->string('id_document_path', 500);
            $table->string('cac_number', 40)->nullable();
            $table->string('cac_document_path', 500)->nullable();
            $table->string('status', 20)->default('submitted'); // submitted|approved|rejected
            $table->string('rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->json('verification_report')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::table('stores', function (Blueprint $table) {
            $table->boolean('on_holiday')->default(false)->after('accepts_pay_on_delivery');
            $table->date('holiday_until')->nullable()->after('on_holiday');
            $table->string('holiday_message', 160)->nullable()->after('holiday_until');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['on_holiday', 'holiday_until', 'holiday_message']);
        });
        Schema::dropIfExists('seller_verifications');
    }
};
