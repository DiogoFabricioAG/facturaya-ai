<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What is known about a credit note whose SUNAT answer was lost. Additive: older notes keep NULL. */
return new class extends Migration
{
    private const COLUMNS = ['resent_at', 'last_checked_at', 'already_registered_at', 'recovered_at'];

    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table): void {
            foreach (self::COLUMNS as $column) {
                $table->timestamp($column)->nullable();
            }
            // The Idempotency-Key of the request that sent it: repeating that request never issues another note.
            $table->string('request_key', 128)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->dropColumn([...self::COLUMNS, 'request_key']);
        });
    }
};
