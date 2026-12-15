<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FAC-01 (historial 2.162): copia de los datos del emisor al emitir la factura y al registrar la nota de crédito
 * (N-2, historial 2.160), y el inicio de vigencia del timbrado junto a su número y su fin de vigencia. Los documentos
 * anteriores quedan en `null`: no se completan con los datos actuales (D-06).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->date('stamp_valid_from')->nullable()->after('stamp_number');
            $table->json('issuer_snapshot')->nullable()->after('customer_address');
        });

        Schema::table('invoice_credit_notes', function (Blueprint $table) {
            $table->json('issuer_snapshot')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['stamp_valid_from', 'issuer_snapshot']);
        });

        Schema::table('invoice_credit_notes', function (Blueprint $table) {
            $table->dropColumn('issuer_snapshot');
        });
    }
};
