<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COB-03 (docs/diseno-cob-caja.md, historial 2.171): la sesión de caja en la que se registró cada cobro y pago a
 * proveedor y, si se anuló, la sesión de la anulación (regla 15). Lo anterior queda en `null`: fuera de toda caja.
 * La solicitud de SEG-04 guarda la sesión elegida para la contrapartida de una anulación (regla 14).
 */
return new class extends Migration
{
    private const TABLES = ['payments', 'supplier_payments'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('cash_session_id')->nullable()->after('status')->constrained('cash_sessions')->restrictOnDelete();
                $table->foreignId('cancel_cash_session_id')->nullable()->after('cancellation_reason_code')->constrained('cash_sessions')->restrictOnDelete();
            });
        }

        Schema::table('operation_approvals', function (Blueprint $table) {
            $table->foreignId('cash_session_id')->nullable()->after('document_date')->constrained('cash_sessions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('operation_approvals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_session_id');
        });

        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('cancel_cash_session_id');
                $table->dropConstrainedForeignId('cash_session_id');
            });
        }
    }
};
