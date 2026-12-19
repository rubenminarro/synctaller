<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CON-02b (docs/diseno-con-02.md, reglas 9 a 12; historial 2.194): liquidaciones de tarjeta y sus adjuntos. Cada cobro
 * de la liquidación es una fila de `payment_settlements` con `card_settlement_id`: así una sola columna única
 * (`open_payment_id`) impide acreditar dos veces un cobro, por transferencia o por liquidación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_processor_id')->constrained('card_processors')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            // Número de la factura-liquidación de la procesadora (regla 9).
            $table->string('document_number', 20);
            // El número mientras la liquidación está vigente (no anulada), o null: una anulada libera su número para
            // cargarla de nuevo. Único con la procesadora, también sin bloqueo (como `open_payment_id`).
            $table->string('open_document_number', 20)->nullable();
            $table->string('stamp_number', 30);
            $table->date('document_date');
            $table->date('credited_on');
            // Guaraníes enteros. Los calcula el backend salvo el IVA de la comisión, que se carga.
            $table->decimal('gross_amount', 14, 2);
            $table->decimal('commission_amount', 14, 2);
            $table->decimal('commission_vat_amount', 14, 2);
            $table->decimal('vat_withholding_amount', 14, 2);
            $table->decimal('income_withholding_amount', 14, 2);
            $table->decimal('expected_net_amount', 14, 2);
            $table->decimal('credited_amount', 14, 2);
            // Acreditado − neto esperado (regla 10).
            $table->decimal('difference_amount', 14, 2)->default(0);
            $table->string('difference_reason', 1000)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 1000)->nullable();
            $table->string('cancellation_reason_code', 30)->nullable();
            $table->timestamps();

            $table->unique(['card_processor_id', 'open_document_number'], 'card_settlements_open_document_unique');
            $table->index(['card_processor_id', 'document_number']);
            $table->index(['status', 'credited_on']);
        });

        Schema::create('card_settlement_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_settlement_id')->constrained('card_settlements')->restrictOnDelete();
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

        Schema::table('payment_settlements', function (Blueprint $table) {
            $table->foreignId('card_settlement_id')->nullable()->after('payment_id')->constrained('card_settlements')->restrictOnDelete();
            // Solo tarjeta; 0 en el resto. La comisión, con IVA incluido.
            $table->decimal('commission_amount', 14, 2)->default(0)->after('bank_charges');
            $table->decimal('vat_withholding_amount', 14, 2)->default(0)->after('commission_amount');
            $table->decimal('income_withholding_amount', 14, 2)->default(0)->after('vat_withholding_amount');
        });
    }

    public function down(): void
    {
        Schema::table('payment_settlements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('card_settlement_id');
            $table->dropColumn(['commission_amount', 'vat_withholding_amount', 'income_withholding_amount']);
        });

        Schema::dropIfExists('card_settlement_documents');
        Schema::dropIfExists('card_settlements');
    }
};
