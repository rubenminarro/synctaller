<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CON-03 (docs/diseno-con-03.md, sección 4; historial 2.196): lotes de pago. Un lote es una transferencia o un cheque de
 * un pagador que paga varias de sus facturas: cada línea es un cobro común (`payments`) y cada retención, una retención
 * común (`invoice_withholdings`), marcados con su lote. La acreditación del lote es una cabecera
 * (`payment_batch_settlements`) con una fila de `payment_settlements` por cobro, como las liquidaciones de tarjeta: así
 * la columna única `open_payment_id` sigue impidiendo acreditar dos veces un cobro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_batches', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            // El pagador: el cliente, o el cliente vinculado de la aseguradora.
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->string('method', 20);
            $table->date('batch_date');
            $table->string('reference', 100);
            $table->string('bank', 100)->nullable();
            // Guaraníes enteros: igual a la suma de sus cobros (regla 4).
            $table->decimal('transfer_amount', 14, 2);
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->string('cancellation_reason_code', 30)->nullable();
            $table->timestamps();

            $table->index(['client_id', 'status']);
            $table->index(['status', 'batch_date']);
        });

        Schema::create('payment_batch_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_batch_id')->constrained('payment_batches')->restrictOnDelete();
            // El lote mientras la acreditación está vigente (no anulada), o null: una sola vigente por lote, también sin
            // bloqueo (como `payment_settlements.open_payment_id`).
            $table->unsignedBigInteger('open_payment_batch_id')->nullable()->unique();
            $table->string('status', 20);
            // Null en una acreditación rechazada: el dinero no llegó.
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->restrictOnDelete();
            $table->date('credited_on')->nullable();
            $table->decimal('credited_amount', 14, 2)->nullable();
            $table->decimal('bank_charges', 14, 2)->default(0);
            // Acreditado + gastos bancarios − importe de la transferencia (regla 11).
            $table->decimal('difference_amount', 14, 2)->default(0);
            $table->string('difference_reason', 1000)->nullable();
            $table->string('rejection_reason', 1000)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->string('cancellation_reason_code', 30)->nullable();
            $table->timestamps();

            $table->index(['payment_batch_id', 'status']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('payment_batch_id')->nullable()->after('invoice_id')->constrained('payment_batches')->restrictOnDelete();
        });

        Schema::table('invoice_withholdings', function (Blueprint $table) {
            $table->foreignId('payment_batch_id')->nullable()->after('invoice_id')->constrained('payment_batches')->restrictOnDelete();
        });

        Schema::table('payment_settlements', function (Blueprint $table) {
            $table->foreignId('payment_batch_settlement_id')->nullable()->after('card_settlement_id')
                ->constrained('payment_batch_settlements', indexName: 'payment_settlements_batch_settlement_foreign')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_settlements', function (Blueprint $table) {
            $table->dropForeign('payment_settlements_batch_settlement_foreign');
            $table->dropColumn('payment_batch_settlement_id');
        });

        Schema::table('invoice_withholdings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_batch_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_batch_id');
        });

        Schema::dropIfExists('payment_batch_settlements');
        Schema::dropIfExists('payment_batches');
    }
};
