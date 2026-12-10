<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One-time codes sent by SMS: sign-in, password and PIN recovery.
 * Only an HMAC of the code is stored, so a database leak doesn't leak codes.
 * Replaces Laravel's password_reset_tokens table, which nothing used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verification_codes', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20); // E.164
            $table->string('purpose', 30); // login | password_reset | pin_reset
            $table->string('code_hash', 64);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['phone', 'purpose', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE verification_codes ADD CONSTRAINT verification_codes_purpose_check CHECK (purpose IN ('login','password_reset','pin_reset'))");
        }

        Schema::dropIfExists('password_reset_tokens');
    }

    public function down(): void
    {
        Schema::dropIfExists('verification_codes');

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('phone', 20)->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }
};
