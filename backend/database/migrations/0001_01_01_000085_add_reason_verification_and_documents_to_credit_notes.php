<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FAC-03 (historial 2.165): motivo tipificado y verificación de la nota de crédito, y sus adjuntos (D-05). Las notas
 * registradas antes quedan sin tipo de motivo y sin verificar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_credit_notes', function (Blueprint $table) {
            $table->string('reason_code', 30)->nullable()->after('reason');
            $table->foreignId('verified_by')->nullable()->after('registered_by')->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable()->after('verified_by');
        });

        Schema::create('credit_note_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_credit_note_id')->constrained('invoice_credit_notes')->restrictOnDelete();
            $table->string('original_name', 255);
            $table->string('path', 255)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->string('notes', 500)->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('deletion_reason', 1000)->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_note_documents');

        Schema::table('invoice_credit_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['reason_code', 'verified_at']);
        });
    }
};
