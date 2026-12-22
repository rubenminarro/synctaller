<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * COB-07 y COB-09 (docs/diseno-cob-saldos.md, sección 4; historial 2.202): saldos a favor del cliente, sus aplicaciones
 * a facturas y sus devoluciones de dinero. Un saldo a favor nace de una nota de crédito que supera el saldo de una
 * factura cobrada (`source_invoice_id`, que suma en su `balance()`) o del remanente de un lote de pago
 * (`payment_batches.credit_remainder_amount`). La aplicación baja el saldo de la factura que la recibe, sin caja; la
 * devolución es un egreso real que en efectivo sale de una sesión de caja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_credits', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            // El titular: el cliente, o el cliente vinculado de la aseguradora (C2-D05).
            $table->foreignId('client_id')->constrained('clients')->restrictOnDelete();
            $table->string('origin', 20);
            $table->foreignId('invoice_credit_note_id')->nullable()->constrained('invoice_credit_notes')->restrictOnDelete();
            // La factura de la nota de crédito: el saldo a favor que nace de ella suma en su saldo (regla 3).
            $table->foreignId('source_invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->foreignId('payment_batch_id')->nullable()->constrained('payment_batches')->restrictOnDelete();
            // Solo si la factura de origen es de anticipo (COB-08): se aplica a la misma OT (C1-D03).
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->restrictOnDelete();
            $table->date('credit_date');
            $table->decimal('amount', 14, 2);
            // Baja administrativa del disponible (regla 15).
            $table->decimal('written_off_amount', 14, 2)->default(0);
            $table->timestamp('written_off_at')->nullable();
            $table->foreignId('written_off_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('written_off_reason', 1000)->nullable();
            $table->string('status', 20);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->string('cancellation_reason_code', 30)->nullable();
            $table->timestamps();

            $table->index(['client_id', 'status']);
            $table->index(['source_invoice_id', 'status']);
        });

        Schema::create('client_credit_applications', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('client_credit_id')->constrained('client_credits')->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->date('application_date');
            $table->decimal('amount', 14, 2);
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->string('cancellation_reason_code', 30)->nullable();
            $table->timestamps();

            $table->index(['invoice_id', 'status']);
            $table->index(['client_credit_id', 'status']);
        });

        Schema::create('client_refunds', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('client_credit_id')->constrained('client_credits')->restrictOnDelete();
            $table->date('refund_date');
            $table->decimal('amount', 14, 2);
            $table->string('method', 20);
            // La cuenta del taller de la que sale una transferencia o un cheque (CON-01).
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->restrictOnDelete();
            $table->string('reference', 100)->nullable();
            $table->string('reason', 1000);
            $table->foreignId('cash_session_id')->nullable()->constrained('cash_sessions')->restrictOnDelete();
            $table->foreignId('cancel_cash_session_id')->nullable()->constrained('cash_sessions')->restrictOnDelete();
            $table->string('status', 20);
            // Quien autorizó: el aprobador de SEG-04, si la devolución pasó por una aprobación (C2-D04).
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            // Quien la ejecutó.
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('rejection_reason', 1000)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->string('cancellation_reason_code', 30)->nullable();
            $table->timestamps();

            $table->index(['client_credit_id', 'status']);
            $table->index(['cash_session_id', 'method']);
            $table->index(['cancel_cash_session_id', 'method']);
        });

        Schema::table('payment_batches', function (Blueprint $table) {
            // Lo que la transferencia trae de más, o sin imputar, que pasó a saldo a favor del pagador (regla 4).
            $table->decimal('credit_remainder_amount', 14, 2)->default(0)->after('transfer_amount');
        });
    }

    public function down(): void
    {
        Schema::table('payment_batches', function (Blueprint $table) {
            $table->dropColumn('credit_remainder_amount');
        });

        Schema::dropIfExists('client_refunds');
        Schema::dropIfExists('client_credit_applications');
        Schema::dropIfExists('client_credits');
    }
};
