<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Guides for motivo 14 (venta sujeta a confirmación del comprador) have no related invoice. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('despatches', function (Blueprint $table): void {
            $table->foreignUlid('invoice_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Never invent an invoice for guides that were issued without one: fail loudly instead.
        if (DB::table('despatches')->whereNull('invoice_id')->exists()) {
            throw new RuntimeException('Hay guías sin factura (motivo 14); no se puede volver invoice_id a obligatorio.');
        }
        Schema::table('despatches', function (Blueprint $table): void {
            $table->foreignUlid('invoice_id')->nullable(false)->change();
        });
    }
};
