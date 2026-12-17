<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic payments (ADR-13): a customer allows one merchant, with the PIN,
 * to charge the wallet up to a maximum, at most once every N days, until
 * either side ends it. Each charge is an ordinary payment intent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_mandates', function (Blueprint $table) {
            $table->string('id', 32)->primary(); // mnd_…
            $table->foreignId('merchant_id')->constrained();
            $table->foreignId('api_key_id')->nullable()->constrained('merchant_api_keys');
            $table->foreignId('payer_user_id')->nullable()->constrained('users');
            $table->string('status', 10)->default('pending'); // pending | active | revoked | expired
            $table->bigInteger('max_amount_minor'); // per charge
            $table->char('currency', 3);
            $table->unsignedSmallInteger('interval_days'); // at most one charge in this many days
            $table->string('merchant_reference', 100)->nullable();
            $table->string('description', 140);
            $table->string('idempotency_key', 80);
            $table->string('ended_by', 10)->nullable(); // customer | merchant
            $table->timestamp('expires_at'); // approve before this
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('last_charged_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['merchant_id', 'idempotency_key']);
            $table->index(['payer_user_id', 'status']);
        });

        Schema::table('payment_intents', function (Blueprint $table) {
            $table->string('mandate_id', 32)->nullable()->index();
            $table->foreign('mandate_id')->references('id')->on('payment_mandates');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE payment_mandates
                    ADD CONSTRAINT payment_mandates_status_check CHECK (status IN ('pending','active','revoked','expired')),
                    ADD CONSTRAINT payment_mandates_limits_check CHECK (max_amount_minor > 0 AND interval_days BETWEEN 1 AND 366),
                    -- Nothing is active without the customer who approved it.
                    ADD CONSTRAINT payment_mandates_active_check CHECK (status <> 'active' OR (payer_user_id IS NOT NULL AND approved_at IS NOT NULL));
                ALTER TABLE payment_intents
                    DROP CONSTRAINT payment_intents_source_check,
                    ADD CONSTRAINT payment_intents_source_check CHECK (source IN ('api','qr_static','mandate')),
                    ADD CONSTRAINT payment_intents_mandate_check CHECK ((source = 'mandate') = (mandate_id IS NOT NULL));
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE payment_intents
                    DROP CONSTRAINT payment_intents_mandate_check,
                    DROP CONSTRAINT payment_intents_source_check,
                    ADD CONSTRAINT payment_intents_source_check CHECK (source IN ('api','qr_static'));
                SQL);
        }
        Schema::table('payment_intents', function (Blueprint $table) {
            $table->dropForeign(['mandate_id']);
            $table->dropColumn('mandate_id');
        });
        Schema::dropIfExists('payment_mandates');
    }
};
