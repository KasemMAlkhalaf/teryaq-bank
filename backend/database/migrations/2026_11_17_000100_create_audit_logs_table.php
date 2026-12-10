<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who did what to which record, and from where. Append-only: in PostgreSQL a
 * trigger refuses UPDATE and DELETE, so not even application code that goes
 * wrong can rewrite history. Retention purges have to be run deliberately by
 * a database owner (ALTER TABLE ... DISABLE TRIGGER), never by the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            // null = the system (seeders, scheduled jobs) or an anonymous request.
            // No ON DELETE action: SET NULL would be an UPDATE, which the trigger refuses.
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->string('action', 80); // e.g. seller.approved, store.member_added
            $table->string('subject_type', 60)->nullable(); // seller | store | user | seller_document
            $table->unsignedBigInteger('subject_id')->nullable();
            // Context and before/after values. Secrets are redacted before writing.
            $table->jsonb('properties')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('action');
            $table->index(['subject_type', 'subject_id']);
            $table->index(['actor_id', 'created_at']);
            $table->index('created_at');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                -- OR REPLACE: migrate:fresh drops tables but leaves functions behind.
                CREATE OR REPLACE FUNCTION audit_logs_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'audit_logs is append-only (% refused)', TG_OP;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER audit_logs_append_only
                    BEFORE UPDATE OR DELETE ON audit_logs
                    FOR EACH ROW EXECUTE FUNCTION audit_logs_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS audit_logs_append_only()');
        }
    }
};
