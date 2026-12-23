<?php

namespace Tests\Feature\Integrity;

use App\Models\InvoiceStamp;
use App\Models\SystemSetting;
use App\Services\AllocationIntegrityService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Invoices\InvoiceTestCase;
use Tests\TestCase;

/**
 * `integrity:check` (VAL-05, docs/diseno-val.md; reglas 6.57) sobre el taller de prueba. Los datos inconsistentes se
 * arman por filas: los servicios no permiten crearlos. La copia con --database y el bloqueo de escrituras se prueban
 * en `Tenancy/IntegrityCheckDatabaseTest`, que necesita una base de taller aparte.
 */
class IntegrityCheckTest extends InvoiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
    }

    private function issuedInvoice(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }
        $invoice = $this->readyInvoice();

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    /**
     * Otra factura emitida, copiada por filas de una que existe (sin sus líneas ni sus documentos): emitir cada una por
     * la API arma una OT completa y tarda varios segundos.
     */
    private function cloneInvoice(array $invoice): array
    {
        $row = (array) DB::table('invoices')->where('id', $invoice['id'])->first();
        unset($row['id']);
        $id = DB::table('invoices')->insertGetId([...$row, 'number' => '001-001-'.self::uniqueDigits(7)]);

        return [...$invoice, 'id' => $id];
    }

    private function cashPayment(array $invoice, int $amount = 1000): int
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", ['amount' => $amount, 'method' => 'cash'])
            ->assertCreated()->json('data.id');
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function check(): array
    {
        $code = Artisan::call('integrity:check', ['--tenant' => TestCase::TEST_TENANT_ID]);

        return [$code, Artisan::output()];
    }

    public function test_sound_data_has_no_findings_and_the_output_has_no_names(): void
    {
        $invoice = $this->issuedInvoice();
        $this->cashPayment($invoice);

        [$code, $output] = $this->check();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('sin hallazgos', $output);
        $this->assertStringContainsString('1 factura(s) emitidas o anuladas de 1 cliente(s)', $output);
        // Antes de la primera sesión de caja, el cobro en efectivo sin sesión es esperable.
        $this->assertMatchesRegularExpression('/Efectivo sin sesión\s*\|\s*esperable/u', $output);
        $this->assertStringNotContainsString(DB::table('invoices')->where('id', $invoice['id'])->value('customer_name'), $output);
    }

    public function test_balance_findings(): void
    {
        // Saldo negativo: un cobro mayor que el total.
        $overpaid = $this->issuedInvoice();
        $payment = $this->cashPayment($overpaid);
        DB::table('payments')->where('id', $payment)->update(['amount' => bcadd($overpaid['totals']['total'], '500', 2)]);

        // Anulada con un cobro vigente.
        $cancelled = $this->cloneInvoice($overpaid);
        $this->cashPayment($cancelled);
        DB::table('invoices')->where('id', $cancelled['id'])->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        // Anulada sin fecha de anulación, de otro cliente: su estado de cuenta sigue debiendo el total y la suma de los
        // saldos, no.
        $undated = $this->issuedInvoice();
        DB::table('invoices')->where('id', $undated['id'])->update(['status' => 'cancelled', 'cancelled_at' => null]);

        [$code, $output] = $this->check();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString("Factura #{$overpaid['id']}", $output);
        $this->assertStringContainsString('Saldo negativo: -500.00', $output);
        $this->assertStringContainsString("Factura #{$cancelled['id']}", $output);
        $this->assertStringContainsString('Anulada con documentos vigentes: 1 cobros', $output);
        $this->assertStringContainsString("Cliente #{$undated['client_id']}", $output);
        $this->assertStringContainsString("no coincide con el saldo final de su estado de cuenta ({$undated['totals']['total']})", $output);
    }

    public function test_allocation_findings_are_reported(): void
    {
        $this->mock(AllocationIntegrityService::class)->shouldReceive('findings')->andReturn([[
            'invariant' => 'porción facturada dos veces',
            'claim' => 'SIN-0001',
            'work_order' => 'OT-0001',
            'version' => 2,
            'detail' => 'La porción del dueño tiene dos facturas vigentes.',
        ]]);

        [$code, $output] = $this->check();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('Siniestro SIN-0001, OT OT-0001, versión 2', $output);
        $this->assertStringContainsString('porción facturada dos veces: La porción del dueño tiene dos facturas vigentes.', $output);
    }

    public function test_cash_without_session_is_expected_allowed_or_a_finding_by_its_date(): void
    {
        $invoice = $this->issuedInvoice();
        $before = $this->cashPayment($invoice);
        $allowed = $this->cashPayment($invoice);
        $required = $this->cashPayment($invoice);

        // Primera sesión de caja el 10 y sesión obligatoria desde el 20 (el ajuste se encendió ese día).
        $register = DB::table('cash_registers')->insertGetId(['name' => 'Caja VAL-05', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cash_sessions')->insert([
            'cash_register_id' => $register, 'status' => 'closed', 'opening_amount' => 0,
            'opened_by' => auth()->id(), 'opened_at' => '2026-11-10 08:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        SystemSetting::updateOrCreate(['key' => 'cash.session_required'], ['value' => '1']);
        DB::table('system_settings')->where('key', 'cash.session_required')->update(['updated_at' => '2026-11-20 08:00:00']);

        DB::table('payments')->where('id', $before)->update(['created_at' => '2026-11-05 10:00:00']);
        DB::table('payments')->where('id', $allowed)->update(['created_at' => '2026-11-15 10:00:00']);
        DB::table('payments')->where('id', $required)->update(['created_at' => '2026-11-25 10:00:00']);

        [$code, $output] = $this->check();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString("Cobro #{$required}", $output);
        $this->assertStringContainsString('con la sesión de caja obligatoria desde el 2026-11-20 08:00:00', $output);
        $this->assertStringNotContainsString("Cobro #{$before}", $output);
        $this->assertStringNotContainsString("Cobro #{$allowed}", $output);
        $this->assertStringContainsString('1 registro(s) en efectivo sin sesión por 1000.00, del 2026-11-05 10:00:00 al 2026-11-05 10:00:00, anteriores a la primera sesión de caja (2026-11-10 08:00:00)', $output);
        $this->assertStringContainsString('1 registro(s) en efectivo sin sesión por 1000.00, del 2026-11-15 10:00:00 al 2026-11-15 10:00:00, con la sesión de caja no obligatoria', $output);
    }

    public function test_a_document_without_issuer_snapshot_is_expected_before_fac_01_and_a_finding_after(): void
    {
        $first = $this->issuedInvoice();
        $old = $this->cloneInvoice($first);
        $late = $this->cloneInvoice($first);

        DB::table('invoices')->where('id', $first['id'])->update(['issue_date' => '2026-12-15']);
        DB::table('invoices')->where('id', $old['id'])->update(['issuer_snapshot' => null, 'issue_date' => '2026-12-14']);
        DB::table('invoices')->where('id', $late['id'])->update(['issuer_snapshot' => null, 'issue_date' => '2026-12-16']);

        [$code, $output] = $this->check();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString("Factura #{$late['id']}", $output);
        $this->assertStringContainsString('posterior al primer documento que la tiene (2026-12-15)', $output);
        $this->assertStringNotContainsString("Factura #{$old['id']}", $output);
        $this->assertStringContainsString('1 documento(s) sin copia, anteriores a FAC-01 (primer documento con copia: 2026-12-15)', $output);
    }

    public function test_the_check_changes_nothing(): void
    {
        $invoice = $this->issuedInvoice();
        $this->cashPayment($invoice);
        DB::table('invoices')->where('id', $invoice['id'])->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        // En MySQL, sin esquema lista las tablas de todas las bases del servidor.
        $schema = DB::getDriverName() === 'sqlite' ? null : DB::getDatabaseName();
        $snapshot = fn () => collect(Schema::getTableListing($schema, schemaQualified: false))
            ->sort()
            ->mapWithKeys(fn (string $table) => [$table => md5(DB::table($table)->get()->toJson())])
            ->all();
        $before = $snapshot();

        [$code] = $this->check();

        $this->assertSame(1, $code);
        $this->assertSame($before, $snapshot());
    }

    public function test_it_refuses_an_unknown_workshop_and_a_copy_without_workshop(): void
    {
        $this->assertSame(1, Artisan::call('integrity:check', ['--tenant' => 999999]));
        $this->assertStringContainsString('Taller #999999: no existe.', Artisan::output());

        $this->assertSame(1, Artisan::call('integrity:check', ['--database' => 'synctaller_taller_val']));
        $this->assertStringContainsString('--database exige --tenant', Artisan::output());
    }
}
