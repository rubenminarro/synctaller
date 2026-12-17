<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COB-06 (docs/diseno-cob-cobranza.md, sección 5; historial 2.174): gestiones de cobranza. Registran un contacto con el
 * cliente por una deuda, con la promesa de pago y el próximo contacto. No cambian saldos ni documentos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->dateTime('contacted_at');
            $table->string('channel', 20);
            $table->string('result', 20);
            $table->string('contact_name', 120)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('promised_amount', 14, 2)->nullable();
            $table->date('promised_date')->nullable();
            $table->date('next_contact_date')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('follow_up_status', 20)->nullable();
            $table->dateTime('follow_up_done_at')->nullable();
            $table->foreignId('follow_up_done_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('reminded_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['client_id', 'contacted_at']);
            $table->index(['follow_up_status', 'next_contact_date']);
            $table->index(['result', 'promised_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_actions');
    }
};
