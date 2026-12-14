<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * INT-04: el número de una nota de crédito vigente es único por timbrado, también
 * entre registros simultáneos sobre facturas distintas. `registered_key` vale 1 si
 * la nota está vigente y nulo si está anulada: los nulos no chocan en un índice
 * único, así que una nota anulada libera su número. Las notas anteriores a V18 sin
 * timbrado tampoco chocan aquí; el servicio las controla (bloquean su número para
 * cualquier timbrado). La regla vigente antes (número único entre las vigentes) era
 * más estricta, así que los datos existentes cumplen el índice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_credit_notes', function (Blueprint $table) {
            $table->unsignedTinyInteger('registered_key')
                ->nullable()
                ->virtualAs("case when status = 'registered' then 1 end");

            $table->unique(['stamp_number', 'number', 'registered_key'], 'credit_notes_registered_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_credit_notes', function (Blueprint $table) {
            $table->dropUnique('credit_notes_registered_key_unique');
        });

        Schema::table('invoice_credit_notes', function (Blueprint $table) {
            $table->dropColumn('registered_key');
        });
    }
};
