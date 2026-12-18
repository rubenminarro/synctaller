<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CON-02a (docs/diseno-con-02.md, historial 2.192): acreditación de los cobros por transferencia y cheque. La
 * acreditación es un registro aparte del cobro: nunca cambia el cobro ni el saldo de la factura. Las columnas de las
 * liquidaciones de tarjeta llegan con CON-02b.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            // El cobro mientras la acreditación está vigente (no anulada), o null: una sola vigente por cobro, también
            // sin bloqueo (el servicio la pone y la quita).
            $table->unsignedBigInteger('open_payment_id')->nullable()->unique();
            $table->string('status', 20);
            // Null en una acreditación rechazada: el dinero no llegó.
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->restrictOnDelete();
            $table->date('credited_on')->nullable();
            // Guaraníes enteros.
            $table->decimal('credited_amount', 14, 2)->nullable();
            $table->decimal('bank_charges', 14, 2)->default(0);
            // Acreditado + gastos bancarios − importe del cobro (regla 5).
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

            $table->index(['payment_id', 'status']);
            $table->index(['status', 'credited_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_settlements');
    }
};
