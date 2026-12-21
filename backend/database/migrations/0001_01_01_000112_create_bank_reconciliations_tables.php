<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CON-04 (docs/diseno-con-04.md, sección 4; historial 2.198): conciliación manual de una cuenta del taller contra el
 * extracto. Tablas propias: no cambia cobros, acreditaciones ni saldos. Cada marca apunta a uno de los tres movimientos
 * del sistema (acreditación suelta, liquidación de tarjeta o acreditación de lote) y ocupa `open_movement_key` mientras
 * su conciliación está vigente: así un movimiento está en una sola conciliación vigente también sin bloqueo (regla 5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            // Fechas del extracto (regla 1).
            $table->date('period_start');
            $table->date('period_end');
            $table->string('statement_reference', 100)->nullable();
            $table->string('status', 20);
            // La cuenta mientras la conciliación está abierta, o null: una abierta por cuenta (regla 10), como
            // `open_payment_id`.
            $table->unsignedBigInteger('open_bank_account_id')->nullable()->unique();
            // Totales de la regla 8, guardados al cerrar.
            $table->decimal('reconciled_amount', 14, 2)->nullable();
            $table->decimal('unreconciled_amount', 14, 2)->nullable();
            $table->decimal('unregistered_amount', 14, 2)->nullable();
            $table->unsignedInteger('reconciled_count')->nullable();
            $table->unsignedInteger('unreconciled_count')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->string('cancellation_reason_code', 30)->nullable();
            $table->timestamps();

            $table->index(['bank_account_id', 'status', 'period_start'], 'bank_reconciliations_account_status_period_index');
        });

        Schema::create('bank_reconciliation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_reconciliation_id')->constrained('bank_reconciliations')->restrictOnDelete();
            // Exactamente una de las tres.
            $table->foreignId('payment_settlement_id')->nullable()->constrained('payment_settlements')->restrictOnDelete();
            $table->foreignId('card_settlement_id')->nullable()->constrained('card_settlements')->restrictOnDelete();
            $table->foreignId('payment_batch_settlement_id')->nullable()
                ->constrained('payment_batch_settlements', indexName: 'bank_rec_items_batch_settlement_foreign')->restrictOnDelete();
            // `payment_settlement:12`, etc., mientras la conciliación está vigente; null al anularla.
            $table->string('open_movement_key', 40)->nullable()->unique();
            // Copia del movimiento al marcarlo.
            $table->decimal('amount', 14, 2);
            $table->date('credited_on');
            // Fecha en el extracto si difiere (regla 6), informativa.
            $table->date('statement_date')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('bank_reconciliation_unregistered_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_reconciliation_id')
                ->constrained('bank_reconciliations', indexName: 'bank_rec_unregistered_lines_reconciliation_foreign')->restrictOnDelete();
            $table->date('statement_date');
            $table->decimal('amount', 14, 2);
            $table->string('description', 255);
            $table->foreignId('created_by')->constrained('users', indexName: 'bank_rec_unregistered_lines_created_by_foreign')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('bank_reconciliation_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_reconciliation_id')
                ->constrained('bank_reconciliations', indexName: 'bank_rec_documents_reconciliation_foreign')->restrictOnDelete();
            $table->string('original_name', 255);
            $table->string('path', 255)->unique();
            $table->string('mime', 100);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->string('notes', 500)->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_reconciliation_documents');
        Schema::dropIfExists('bank_reconciliation_unregistered_lines');
        Schema::dropIfExists('bank_reconciliation_items');
        Schema::dropIfExists('bank_reconciliations');
    }
};
