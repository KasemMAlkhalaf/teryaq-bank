<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2: money movement.
 *
 * - agent wallets (the agent's float) join the ledger account types;
 * - cash_out_requests: a customer's withdrawal waiting for an agent;
 * - kyc_submissions / kyc_documents: identity review for level 2;
 * - aml_alerts: what the first monitoring rules flagged;
 * - ledger_requests: postings staff ask for, which a second person approves.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE ledger_accounts DROP CONSTRAINT ledger_accounts_type_check;
                ALTER TABLE ledger_accounts ADD CONSTRAINT ledger_accounts_type_check
                    CHECK (type IN ('customer_wallet','merchant_wallet','agent_wallet','system'));
                DROP INDEX ledger_accounts_one_wallet;
                CREATE UNIQUE INDEX ledger_accounts_one_wallet ON ledger_accounts (owner_user_id, type, currency)
                    WHERE type IN ('customer_wallet','merchant_wallet','agent_wallet');
                SQL);
        }

        Schema::create('cash_out_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('wallet_id')->constrained('ledger_accounts');
            $table->bigInteger('amount_minor');
            $table->bigInteger('fee_minor');
            // The 6-digit code, encrypted (APP_KEY): the customer can show it
            // again in the app until it expires; staff never see it.
            $table->text('code');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('status', 12)->default('pending'); // pending | completed | cancelled | expired
            $table->string('idempotency_key', 100);
            $table->foreignId('hold_entry_id')->constrained('journal_entries');
            $table->foreignId('settle_entry_id')->nullable()->constrained('journal_entries');
            $table->foreignId('agent_account_id')->nullable()->constrained('ledger_accounts');
            $table->timestamp('expires_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('kyc_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->unsignedSmallInteger('level')->default(2);
            $table->string('status', 10)->default('pending'); // pending | approved | rejected
            $table->string('id_type', 20); // national_id | passport
            $table->text('id_number'); // encrypted
            // HMAC of type + number: one identity can back only one approved account.
            $table->char('id_number_hash', 64);
            $table->string('full_name', 150);
            $table->date('birth_date');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('kyc_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('kyc_submissions')->cascadeOnDelete();
            $table->string('kind', 10); // front | back | selfie
            $table->string('path', 255); // on the private disk; never a public URL
            $table->string('mime', 50);
            $table->unsignedInteger('size');
            $table->char('sha256', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['submission_id', 'kind']);
        });

        Schema::create('aml_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('entry_id')->nullable()->constrained('journal_entries');
            $table->string('rule', 30); // large_transaction | structuring | velocity | new_account
            $table->string('severity', 10); // low | medium | high
            $table->jsonb('details');
            $table->string('status', 10)->default('open'); // open | cleared | escalated
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'rule', 'created_at']);
        });

        Schema::create('ledger_requests', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20); // adjustment | reversal | agent_float
            $table->string('status', 10)->default('pending'); // pending | approved | rejected | failed
            $table->jsonb('payload'); // accounts, amount, entry reference …
            $table->bigInteger('amount_minor');
            $table->string('reason', 500);
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained('journal_entries');
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE cash_out_requests
                    ADD CONSTRAINT cash_out_status_check CHECK (status IN ('pending','completed','cancelled','expired')),
                    ADD CONSTRAINT cash_out_amount_check CHECK (amount_minor > 0 AND fee_minor >= 0);
                ALTER TABLE kyc_submissions
                    ADD CONSTRAINT kyc_status_check CHECK (status IN ('pending','approved','rejected')),
                    ADD CONSTRAINT kyc_id_type_check CHECK (id_type IN ('national_id','passport'));
                -- One open submission per person; one approved account per identity.
                CREATE UNIQUE INDEX kyc_one_pending ON kyc_submissions (user_id) WHERE status = 'pending';
                CREATE UNIQUE INDEX kyc_one_identity ON kyc_submissions (id_number_hash) WHERE status = 'approved';
                ALTER TABLE kyc_documents ADD CONSTRAINT kyc_documents_kind_check CHECK (kind IN ('front','back','selfie'));
                ALTER TABLE aml_alerts
                    ADD CONSTRAINT aml_status_check CHECK (status IN ('open','cleared','escalated')),
                    ADD CONSTRAINT aml_severity_check CHECK (severity IN ('low','medium','high'));
                ALTER TABLE ledger_requests
                    ADD CONSTRAINT ledger_requests_type_check CHECK (type IN ('adjustment','reversal','agent_float')),
                    ADD CONSTRAINT ledger_requests_status_check CHECK (status IN ('pending','approved','rejected','failed')),
                    -- The two-person rule, in the database too.
                    ADD CONSTRAINT ledger_requests_four_eyes CHECK (reviewed_by IS NULL OR reviewed_by <> requested_by);
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_requests');
        Schema::dropIfExists('aml_alerts');
        Schema::dropIfExists('kyc_documents');
        Schema::dropIfExists('kyc_submissions');
        Schema::dropIfExists('cash_out_requests');
    }
};
