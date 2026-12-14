<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Autorización adicional de operaciones sensibles (SEG-04, historial 2.156, docs/diseno-seg-04.md).
 *
 * `operation_policies`: la política de cada operación del taller. Sin fila, la operación vale `none` y funciona como
 * antes. `operation_approvals`: las solicitudes que esperan, o tuvieron, la decisión de otro usuario. Guardan lo que
 * pidió el solicitante (motivo y tipo de motivo) para aplicarlo tal cual al aprobar, y el monto y la fecha del documento
 * al pedir, para la bandeja y para auditar el umbral.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_policies', function (Blueprint $table) {
            $table->id();
            $table->string('operation', 40)->unique();
            $table->string('mode', 20)->default('none');
            // Umbrales opcionales: sin valor, la política se aplica siempre. Monto en guaraníes enteros.
            $table->decimal('min_amount', 14, 2)->nullable();
            $table->unsignedInteger('min_age_days')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('operation_approvals', function (Blueprint $table) {
            $table->id();
            $table->string('operation', 40);
            $table->morphs('approvable');
            $table->string('status', 20)->default('pending');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('requested_at');
            $table->string('reason', 1000);
            $table->string('reason_code', 30)->nullable();
            $table->decimal('amount', 14, 2);
            $table->date('document_date')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_notes', 1000)->nullable();
            $table->timestamps();

            $table->index(['status', 'operation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_approvals');
        Schema::dropIfExists('operation_policies');
    }
};
