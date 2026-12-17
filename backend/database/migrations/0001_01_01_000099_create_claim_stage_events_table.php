<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SIN-02 (docs/diseno-sin-02.md, sección 5; historial 2.178): etapas operativas del siniestro, registradas a mano. Una
 * abierta por siniestro (`ended_at` vacío), controlado en ClaimStageService con el siniestro bloqueado. No cambian el
 * estado del siniestro. Los siniestros existentes quedan sin etapa (P-7).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('claim_stage_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('claim_id')->constrained()->restrictOnDelete();
            $table->string('stage', 30);
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->string('end_reason', 20)->nullable();
            $table->foreignId('assigned_to')->constrained('users')->restrictOnDelete();
            $table->string('waiting_on', 20)->nullable();
            $table->date('next_follow_up_date')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['claim_id', 'ended_at']);
            $table->index('next_follow_up_date');
        });

        Schema::create('claim_stage_event_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('claim_stage_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('claim_document_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['claim_stage_event_id', 'claim_document_id'], 'claim_stage_event_documents_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('claim_stage_event_documents');
        Schema::dropIfExists('claim_stage_events');
    }
};
