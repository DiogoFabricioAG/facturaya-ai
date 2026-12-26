<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Credit notes for an agreed amount (SUNAT reasons 04 and 09) have a line that is not a product of the
 * invoice, and reason 13 carries the new balance and installments. Additive: older notes keep their data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->decimal('outstanding_amount', 14, 2)->nullable();
            $table->json('installments')->nullable();
        });
        Schema::table('credit_note_items', function (Blueprint $table): void {
            $table->foreignId('invoice_draft_item_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Never drop fiscal data of notes already issued this way: fail loudly instead.
        if (DB::table('credit_note_items')->whereNull('invoice_draft_item_id')->exists()) {
            throw new RuntimeException('Hay notas de crédito por importe o por condiciones de pago; no se puede revertir.');
        }
        Schema::table('credit_note_items', function (Blueprint $table): void {
            $table->foreignId('invoice_draft_item_id')->nullable(false)->change();
        });
        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->dropColumn(['outstanding_amount', 'installments']);
        });
    }
};
