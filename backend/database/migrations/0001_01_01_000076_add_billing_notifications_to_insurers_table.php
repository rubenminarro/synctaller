<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M11, avisos de cobro a la aseguradora: una casilla por tipo de aviso (factura por vencer y factura vencida),
 * apagadas por defecto. Las aseguradoras existentes quedan sin avisos hasta que el taller los active.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurers', function (Blueprint $table) {
            $table->boolean('notify_invoice_due_soon')->default(false)->after('deductible_billing_mode');
            $table->boolean('notify_invoice_overdue')->default(false)->after('notify_invoice_due_soon');
        });
    }

    public function down(): void
    {
        Schema::table('insurers', function (Blueprint $table) {
            $table->dropColumn(['notify_invoice_due_soon', 'notify_invoice_overdue']);
        });
    }
};
