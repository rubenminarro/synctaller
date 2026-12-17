<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SIN-01 (docs/diseno-sin-01.md, sección 6; historial 2.176): presupuestos complementarios. Tipo y presupuesto padre,
 * envío a la aseguradora y los ítems de diagnóstico que motivan el presupuesto. Los presupuestos existentes quedan
 * "inicial", sin padre ni fecha de envío (P-7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->string('kind', 20)->default('initial')->after('status');
            $table->foreignId('parent_budget_id')->nullable()->after('kind')->constrained('budgets')->restrictOnDelete();
            $table->date('insurer_sent_at')->nullable()->after('approved_at');
            $table->string('insurer_sent_channel', 20)->nullable()->after('insurer_sent_at');
            $table->foreignId('insurer_sent_by')->nullable()->after('insurer_sent_channel')->constrained('users')->nullOnDelete();
        });

        Schema::create('budget_diagnostic_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('budget_id')->constrained()->cascadeOnDelete();
            $table->foreignId('diagnostic_item_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['budget_id', 'diagnostic_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_diagnostic_item');

        Schema::table('budgets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('insurer_sent_by');
            $table->dropColumn(['insurer_sent_channel', 'insurer_sent_at']);
            $table->dropConstrainedForeignId('parent_budget_id');
            $table->dropColumn('kind');
        });
    }
};
