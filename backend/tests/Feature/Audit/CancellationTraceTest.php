<?php

namespace Tests\Feature\Audit;

use App\Enums\CancellationReasonCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * SEG-03 (historial 2.154): toda anulación deja quién, cuándo, por qué (texto obligatorio) y, opcional, el motivo
 * tipificado. Una tabla nueva que se anula sigue el patrón y se agrega a la lista: este test lo exige.
 */
class CancellationTraceTest extends TestCase
{
    use RefreshDatabase;

    private const CANCELLABLE = [
        'bank_reconciliations',
        'card_settlements',
        'cash_movements',
        'claims',
        'client_credit_applications',
        'client_credits',
        'client_refunds',
        'invoice_credit_notes',
        'invoice_withholdings',
        'invoices',
        'payment_batch_settlements',
        'payment_batches',
        'payment_settlements',
        'payments',
        'purchases',
        'receptions',
        'supplier_payments',
        'vehicle_deliveries',
    ];

    private const TRACE = ['cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_reason_code'];

    public function test_every_cancellable_table_keeps_the_full_trace(): void
    {
        // Solo la base del taller: en MySQL getTables() sin esquema lista todas las del servidor.
        $withTrace = collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
            ->filter(fn (string $table) => collect(self::TRACE)->contains(fn (string $column) => Schema::hasColumn($table, $column)))
            ->sort()
            ->values()
            ->all();

        // Una tabla con solo parte del patrón (o una nueva sin agregar a la lista) aparece acá.
        $this->assertSame(self::CANCELLABLE, $withTrace);

        foreach (self::CANCELLABLE as $table) {
            $this->assertTrue(Schema::hasColumns($table, self::TRACE), "{$table} no tiene la traza completa de la anulación.");
        }
    }

    public function test_the_reason_code_catalog(): void
    {
        $this->assertSame(
            ['data_entry_error', 'duplicate', 'client_request', 'wrong_data', 'other'],
            CancellationReasonCode::values()
        );
        $this->assertSame(['value' => 'duplicate', 'label' => 'Duplicado'], CancellationReasonCode::present(CancellationReasonCode::DUPLICATE));
        $this->assertNull(CancellationReasonCode::present(null));
    }
}
