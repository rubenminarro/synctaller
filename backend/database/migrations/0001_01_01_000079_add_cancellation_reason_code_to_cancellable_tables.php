<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEG-03 (historial 2.154): motivo tipificado opcional en cada documento que se anula, además del texto obligatorio.
 * Valores de App\Enums\CancellationReasonCode. Las anulaciones anteriores quedan sin código.
 */
return new class extends Migration
{
    public const TABLES = [
        'invoices',
        'invoice_credit_notes',
        'invoice_withholdings',
        'payments',
        'supplier_payments',
        'purchases',
        'vehicle_deliveries',
        'receptions',
        'claims',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('cancellation_reason_code', 30)->nullable()->after('cancellation_reason');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('cancellation_reason_code');
            });
        }
    }
};
