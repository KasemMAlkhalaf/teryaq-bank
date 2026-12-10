<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The double-entry ledger: the single source of truth for money (ADR-2).
 *
 * - ledger_accounts: wallets and the bank's own accounts. balance_minor is a
 *   running total kept in step with the lines, in the account's normal side.
 * - journal_entries: one business event (a deposit, a transfer, a reversal).
 * - journal_lines: its debits and credits.
 *
 * The database itself guarantees, whatever the application does:
 * - every entry balances (debits = credits, per currency) and has 2+ lines;
 * - amounts are positive; a line's currency is its account's currency;
 * - entries and lines are never updated or deleted (corrections are new,
 *   reversing entries);
 * - an account can't go below zero unless it is allowed to (suspense);
 * - an entry is reversed at most once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            // Wallets: 12 digits with a check digit. Bank accounts: SYS-…
            $table->string('number', 20)->unique();
            $table->string('type', 20); // customer_wallet | merchant_wallet | system
            $table->string('name_ar', 150)->nullable();
            $table->foreignId('owner_user_id')->nullable()->constrained('users');
            $table->char('currency', 3);
            $table->string('normal_side', 6); // debit | credit
            $table->string('status', 10)->default('active'); // active | frozen | closed
            $table->boolean('allow_negative')->default(false);
            $table->bigInteger('balance_minor')->default(0);
            $table->timestamp('frozen_at')->nullable();
            $table->string('frozen_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['id', 'currency']); // target of the lines' composite FK
            $table->index(['type', 'status']);
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 30)->unique(); // shown to customers: TB…
            $table->string('type', 30);
            $table->string('description', 255);
            // Same key + same request = the same entry (retries are safe).
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->char('request_hash', 64)->nullable();
            $table->foreignId('reverses_entry_id')->nullable()->unique()->constrained('journal_entries');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->jsonb('metadata')->nullable();
            $table->timestamp('posted_at')->useCurrent();

            $table->index(['type', 'posted_at']);
            $table->index('posted_at');
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_id')->constrained('journal_entries');
            $table->unsignedBigInteger('account_id');
            $table->char('currency', 3);
            $table->string('direction', 6); // debit | credit
            $table->bigInteger('amount_minor');
            // The account's balance right after this line: statements need no sums.
            $table->bigInteger('balance_after_minor');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign(['account_id', 'currency'])->references(['id', 'currency'])->on('ledger_accounts');
            $table->index(['account_id', 'id']);
            $table->index('entry_id');
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE ledger_accounts
                ADD CONSTRAINT ledger_accounts_type_check CHECK (type IN ('customer_wallet','merchant_wallet','system')),
                ADD CONSTRAINT ledger_accounts_side_check CHECK (normal_side IN ('debit','credit')),
                ADD CONSTRAINT ledger_accounts_status_check CHECK (status IN ('active','frozen','closed')),
                ADD CONSTRAINT ledger_accounts_currency_check CHECK (currency ~ '^[A-Z]{3}$'),
                ADD CONSTRAINT ledger_accounts_balance_check CHECK (allow_negative OR balance_minor >= 0),
                ADD CONSTRAINT ledger_accounts_owner_check CHECK ((type = 'system') = (owner_user_id IS NULL));

            -- One wallet per customer per currency.
            CREATE UNIQUE INDEX ledger_accounts_one_wallet ON ledger_accounts (owner_user_id, type, currency)
                WHERE type IN ('customer_wallet','merchant_wallet');

            CREATE SEQUENCE IF NOT EXISTS wallet_number_seq START 1;

            ALTER TABLE journal_entries
                ADD CONSTRAINT journal_entries_type_check
                CHECK (type IN ('deposit','withdrawal','transfer','payment','refund','fee','adjustment','reversal'));

            ALTER TABLE journal_lines
                ADD CONSTRAINT journal_lines_direction_check CHECK (direction IN ('debit','credit')),
                ADD CONSTRAINT journal_lines_amount_check CHECK (amount_minor > 0);

            -- Append-only. OR REPLACE: migrate:fresh drops tables, not functions.
            CREATE OR REPLACE FUNCTION ledger_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only (% refused)', TG_TABLE_NAME, TG_OP;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER journal_entries_append_only BEFORE UPDATE OR DELETE ON journal_entries
                FOR EACH ROW EXECUTE FUNCTION ledger_append_only();
            CREATE TRIGGER journal_lines_append_only BEFORE UPDATE OR DELETE ON journal_lines
                FOR EACH ROW EXECUTE FUNCTION ledger_append_only();

            -- Balanced entries, checked when the transaction commits (deferred), so
            -- the lines of one entry can be written one by one. The ledger service
            -- also forces the check right after posting (SET CONSTRAINTS … IMMEDIATE).
            CREATE OR REPLACE FUNCTION journal_entry_balanced() RETURNS trigger AS $$
            DECLARE
                line_count integer;
                unbalanced integer;
            BEGIN
                SELECT count(*) INTO line_count FROM journal_lines WHERE entry_id = NEW.entry_id;
                IF line_count < 2 THEN
                    RAISE EXCEPTION 'journal entry % has % line(s); at least 2 are required', NEW.entry_id, line_count;
                END IF;
                SELECT count(*) INTO unbalanced FROM (
                    SELECT currency
                    FROM journal_lines WHERE entry_id = NEW.entry_id
                    GROUP BY currency
                    HAVING sum(CASE WHEN direction = 'debit' THEN amount_minor ELSE -amount_minor END) <> 0
                ) t;
                IF unbalanced > 0 THEN
                    RAISE EXCEPTION 'journal entry % does not balance', NEW.entry_id;
                END IF;
                RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;

            CREATE CONSTRAINT TRIGGER journal_lines_balanced
                AFTER INSERT ON journal_lines
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION journal_entry_balanced();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('ledger_accounts');
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS ledger_append_only(); DROP FUNCTION IF EXISTS journal_entry_balanced(); DROP SEQUENCE IF EXISTS wallet_number_seq;');
        }
    }
};
