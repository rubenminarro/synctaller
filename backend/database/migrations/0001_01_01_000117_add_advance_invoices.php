<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COB-08 (docs/diseno-cob-saldos.md, sección 4; historial 2.204): facturas de anticipo de la OT. Cobrar un anticipo hace
 * nacer el IVA (C1-D01), así que se documenta con una factura (`kind = advance`). La factura final de la OT va por la
 * diferencia (C1-D02): lleva una línea de descuento por cada anticipo emitido del mismo cliente, marcada con
 * `invoice_items.advance_invoice_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // `standard` (la factura de la OT o del reparto) o `advance` (anticipo). Las de anticipo no cuentan como la
            // factura de la OT (regla 18).
            $table->string('kind', 20)->default('standard')->after('allocation_id');
            // Sin `status`: cambiar el estado reescribiría una entrada de un índice con la clave foránea, y MySQL bloquearía
            // la OT al anular una factura (deadlock con la generación de la factura final).
            $table->index(['work_order_id', 'kind'], 'invoices_work_order_kind_index');
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            // La línea de descuento del anticipo en la factura final (regla 19): no se edita.
            $table->foreignId('advance_invoice_id')->nullable()->after('allocation_line_id')
                ->constrained('invoices', indexName: 'invoice_items_advance_invoice_id_foreign')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropForeign('invoice_items_advance_invoice_id_foreign');
            $table->dropColumn('advance_invoice_id');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('invoices_work_order_kind_index');
            $table->dropColumn('kind');
        });
    }
};
