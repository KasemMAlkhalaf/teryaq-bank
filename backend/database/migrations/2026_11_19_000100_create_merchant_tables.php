<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3: merchants and payments.
 *
 * - merchants: a business that accepts Teryaq Bank payments (approved by
 *   compliance), with a merchant wallet and a public code for its shop QR.
 * - merchant_api_keys: server credentials (Teryaq Market…), only a hash of
 *   the secret is stored; each key may have a signed webhook endpoint.
 * - payment_intents: "pay this merchant this amount", paid once by a customer.
 * - payment_refunds: money returned from a paid intent, partly or fully.
 * - webhook_deliveries: event notifications to merchants, retried with backoff.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->unique()->constrained('users');
            $table->string('name', 120);
            $table->string('category', 40);
            $table->string('code', 12)->unique(); // in the shop QR: teryaqpay://m/{code}
            $table->string('status', 10)->default('pending'); // pending | active | suspended | rejected
            $table->unsignedSmallInteger('fee_bp'); // merchant fee, basis points (100 = 1%)
            $table->foreignId('wallet_id')->nullable()->unique()->constrained('ledger_accounts');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('status_reason', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('merchant_api_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained();
            $table->string('name', 60);
            $table->string('key_id', 32)->unique(); // public half: tbk_…
            $table->char('secret_hash', 64); // HMAC of the secret half
            $table->string('webhook_url', 255)->nullable();
            $table->text('webhook_secret'); // encrypted; signs our webhooks
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });

        Schema::create('payment_intents', function (Blueprint $table) {
            $table->string('id', 32)->primary(); // pi_…
            $table->foreignId('merchant_id')->constrained();
            $table->foreignId('api_key_id')->nullable()->constrained('merchant_api_keys');
            $table->string('source', 12); // api | qr_static
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 20)->default('requires_payment'); // requires_payment | succeeded | cancelled | expired
            $table->string('merchant_reference', 100)->nullable(); // e.g. the market order number
            $table->string('description', 140)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->foreignId('payer_user_id')->nullable()->constrained('users');
            $table->foreignId('entry_id')->nullable()->constrained('journal_entries');
            $table->bigInteger('fee_minor')->default(0);
            $table->bigInteger('refunded_minor')->default(0);
            $table->jsonb('metadata')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['merchant_id', 'idempotency_key']);
            $table->index(['merchant_id', 'created_at']);
            $table->index(['merchant_id', 'merchant_reference']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->string('id', 32)->primary(); // re_…
            $table->string('intent_id', 32);
            $table->foreign('intent_id')->references('id')->on('payment_intents');
            $table->bigInteger('amount_minor');
            $table->bigInteger('fee_returned_minor');
            $table->string('reason', 255);
            $table->string('idempotency_key', 100);
            $table->foreignId('entry_id')->constrained('journal_entries');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['intent_id', 'idempotency_key']);
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained();
            $table->foreignId('api_key_id')->constrained('merchant_api_keys');
            $table->string('event', 40);
            $table->jsonb('payload');
            $table->string('url', 255);
            $table->string('status', 10)->default('pending'); // pending | delivered | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('last_response_code')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE merchants
                    ADD CONSTRAINT merchants_status_check CHECK (status IN ('pending','active','suspended','rejected')),
                    ADD CONSTRAINT merchants_fee_check CHECK (fee_bp <= 1000);
                ALTER TABLE payment_intents
                    ADD CONSTRAINT payment_intents_status_check CHECK (status IN ('requires_payment','succeeded','cancelled','expired')),
                    ADD CONSTRAINT payment_intents_source_check CHECK (source IN ('api','qr_static')),
                    ADD CONSTRAINT payment_intents_amount_check CHECK (amount_minor > 0 AND fee_minor >= 0 AND fee_minor <= amount_minor),
                    -- Never refund more than was paid.
                    ADD CONSTRAINT payment_intents_refund_check CHECK (refunded_minor >= 0 AND refunded_minor <= amount_minor),
                    ADD CONSTRAINT payment_intents_paid_check CHECK ((status = 'succeeded') = (entry_id IS NOT NULL));
                ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_amount_check CHECK (amount_minor > 0 AND fee_returned_minor >= 0);
                ALTER TABLE webhook_deliveries ADD CONSTRAINT webhook_deliveries_status_check CHECK (status IN ('pending','delivered','failed'));
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('payment_refunds');
        Schema::dropIfExists('payment_intents');
        Schema::dropIfExists('merchant_api_keys');
        Schema::dropIfExists('merchants');
    }
};
