<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SIN-03 (docs/diseno-sin-03.md, sección 6; historial 2.180): vigencia de la autorización de la aseguradora, motivo de
 * rechazo por línea, plazo habitual de la aseguradora y sus requisitos como lista de control del siniestro. Nada de esto
 * bloquea una operación (D-11). Los datos anteriores quedan vacíos ("sin dato").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurer_authorizations', function (Blueprint $table) {
            $table->date('valid_until')->nullable()->after('decided_at');
        });

        Schema::table('insurer_authorization_items', function (Blueprint $table) {
            $table->string('rejection_reason', 30)->nullable()->after('decision');
        });

        Schema::table('insurers', function (Blueprint $table) {
            $table->unsignedSmallInteger('authorization_validity_days')->nullable()->after('payment_term_days');
        });

        Schema::create('insurer_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('insurer_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->string('stage', 30)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['insurer_id', 'is_active']);
        });

        Schema::create('claim_requirement_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('claim_id')->constrained()->restrictOnDelete();
            $table->foreignId('insurer_requirement_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->string('notes', 500)->nullable();
            $table->foreignId('claim_document_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('checked_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('checked_at');
            $table->timestamps();

            $table->unique(['claim_id', 'insurer_requirement_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('claim_requirement_checks');
        Schema::dropIfExists('insurer_requirements');

        Schema::table('insurers', function (Blueprint $table) {
            $table->dropColumn('authorization_validity_days');
        });

        Schema::table('insurer_authorization_items', function (Blueprint $table) {
            $table->dropColumn('rejection_reason');
        });

        Schema::table('insurer_authorizations', function (Blueprint $table) {
            $table->dropColumn('valid_until');
        });
    }
};
