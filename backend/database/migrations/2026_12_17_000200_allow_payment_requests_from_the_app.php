<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-14: the owner asks for an amount from the app (source `app`), and the
 * customer opens it by touching the phone (NFC) or scanning its QR code.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->sources("'api','qr_static','mandate','app'");
    }

    public function down(): void
    {
        DB::table('payment_intents')->where('source', 'app')->update(['source' => 'api']);
        $this->sources("'api','qr_static','mandate'");
    }

    private function sources(string $list): void
    {
        DB::statement("ALTER TABLE payment_intents DROP CONSTRAINT payment_intents_source_check, ADD CONSTRAINT payment_intents_source_check CHECK (source IN ($list))");
    }
};
