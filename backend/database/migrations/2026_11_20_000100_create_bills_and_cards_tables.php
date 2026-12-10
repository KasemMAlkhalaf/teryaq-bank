<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6.
 *
 * - bill_payments: a customer paid a biller. The money is taken first (into
 *   SYS-BILLERS-PAYABLE), then the biller is told through its adapter; if the
 *   biller refuses, the entry is reversed and the customer gets it back.
 * - cards / card_transactions: virtual cards issued by a licensed partner.
 *   Only the issuer's token and the last four digits are kept — never the
 *   card number or CVV. Each authorization the issuer sends is one row,
 *   unique by the issuer's id, so retries never charge twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_payments', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 30)->unique(); // ours, sent to the biller
            $table->foreignId('user_id')->constrained();
            $table->foreignId('wallet_id')->constrained('ledger_accounts');
            $table->string('biller', 40);
            $table->string('account', 40); // subscriber / phone number at the biller
            $table->string('customer_name', 120)->nullable(); // masked, as the biller returned it
            $table->bigInteger('amount_minor');
            $table->bigInteger('fee_minor')->default(0);
            $table->string('status', 12); // processing | paid | refunded
            $table->string('biller_reference', 80)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->string('idempotency_key', 100);
            $table->foreignId('entry_id')->constrained('journal_entries');
            $table->foreignId('refund_entry_id')->nullable()->constrained('journal_entries');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('wallet_id')->constrained('ledger_accounts');
            $table->string('issuer_token', 80)->unique(); // the partner's id for the card
            $table->string('brand', 20);
            $table->char('last4', 4);
            $table->unsignedSmallInteger('exp_month');
            $table->unsignedSmallInteger('exp_year');
            $table->string('holder_name', 60);
            $table->string('status', 10)->default('active'); // active | frozen | closed
            $table->bigInteger('daily_limit_minor');
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('card_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_id')->constrained();
            $table->string('authorization_id', 80)->unique(); // the issuer's id: one row per authorization
            $table->bigInteger('amount_minor');
            $table->string('merchant_name', 120);
            $table->string('merchant_category', 10)->nullable();
            $table->string('status', 10); // approved | declined | reversed
            $table->string('decline_code', 40)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained('journal_entries');
            $table->foreignId('reversal_entry_id')->nullable()->constrained('journal_entries');
            $table->timestamps();

            $table->index(['card_id', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE bill_payments
                    ADD CONSTRAINT bill_payments_status_check CHECK (status IN ('processing','paid','refunded')),
                    ADD CONSTRAINT bill_payments_amount_check CHECK (amount_minor > 0 AND fee_minor >= 0);
                ALTER TABLE cards
                    ADD CONSTRAINT cards_status_check CHECK (status IN ('active','frozen','closed')),
                    ADD CONSTRAINT cards_last4_check CHECK (last4 ~ '^[0-9]{4}$'),
                    ADD CONSTRAINT cards_limit_check CHECK (daily_limit_minor > 0);
                ALTER TABLE card_transactions
                    ADD CONSTRAINT card_tx_status_check CHECK (status IN ('approved','declined','reversed')),
                    ADD CONSTRAINT card_tx_amount_check CHECK (amount_minor > 0),
                    ADD CONSTRAINT card_tx_approved_check CHECK ((status = 'declined') = (entry_id IS NULL));
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('card_transactions');
        Schema::dropIfExists('cards');
        Schema::dropIfExists('bill_payments');
    }
};
