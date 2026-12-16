<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COB-03 (docs/diseno-cob-caja.md, historial 2.171): movimientos manuales de efectivo de una sesión (ingreso, egreso o
 * retiro). Inmutables: se anulan con motivo mientras su sesión está abierta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_session_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 14, 2);
            $table->string('description', 255);
            $table->string('status', 20);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('cancellation_reason')->nullable();
            $table->string('cancellation_reason_code', 30)->nullable();
            $table->timestamps();

            $table->index(['cash_session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
    }
};
