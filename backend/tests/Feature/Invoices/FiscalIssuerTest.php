<?php

namespace Tests\Feature\Invoices;

use App\Models\Invoice;
use App\Services\FiscalIssuer;
use App\Services\StampIssuer;
use App\Support\FiscalAssignment;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * FAC-05: la facturación comercial delega la numeración y los datos fiscales en `FiscalIssuer`. El comportamiento del
 * timbrado sigue cubierto por `InvoiceIssueTest`, sin cambios.
 */
class FiscalIssuerTest extends InvoiceTestCase
{
    public function test_the_container_resolves_the_stamp_issuer(): void
    {
        $this->assertInstanceOf(StampIssuer::class, app(FiscalIssuer::class));
    }

    public function test_issue_saves_what_the_fiscal_issuer_assigns_without_touching_stamps(): void
    {
        $this->actingAsAdmin();
        // Un timbrado real, solo para que el Request acepte su id: el emisor de prueba no lo usa.
        $stamp = $this->createStamp()->assertCreated()->json('data');
        $fake = $this->fakeIssuer('002-003-0000042');

        $invoice = $this->readyInvoice();

        $this->postJson("/api/invoices/{$invoice['id']}/issue", ['invoice_stamp_id' => $stamp['id']])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'issued')
            ->assertJsonPath('data.number', '002-003-0000042')
            ->assertJsonPath('data.stamp.stamp_number', '87654321')
            ->assertJsonPath('data.stamp.valid_until', '2027-06-30');

        $this->assertSame([[$invoice['id'], $stamp['id'], now()->toDateString()]], $fake->calls);
        $this->assertSame(1, (int) DB::table('invoice_stamps')->where('id', $stamp['id'])->value('next_number'));
    }

    public function test_the_fiscal_issuer_is_not_called_when_the_invoice_is_not_issuable(): void
    {
        $this->actingAsAdmin();
        $fake = $this->fakeIssuer('002-003-0000042');

        $invoice = $this->readyInvoice();
        $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk();

        $this->postJson("/api/invoices/{$invoice['id']}/issue")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVOICE_NOT_ISSUABLE');

        $this->assertCount(1, $fake->calls);
    }

    public function test_a_number_conflict_uses_the_message_of_the_assignment(): void
    {
        $this->actingAsAdmin();
        $this->fakeIssuer('002-003-0000042');

        $first = $this->readyInvoice();
        $this->postJson("/api/invoices/{$first['id']}/issue")->assertOk();

        $second = $this->readyInvoice();
        $this->postJson("/api/invoices/{$second['id']}/issue")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'INVOICE_NUMBER_CONFLICT')
            ->assertJsonPath('message', 'Número 002-003-0000042 repetido (emisor de prueba).');

        $this->assertSame('draft', Invoice::find($second['id'])->status->value);
    }

    public function test_the_commercial_service_does_not_know_the_stamp(): void
    {
        $source = file_get_contents(app_path('Services/InvoiceService.php'));

        $this->assertStringNotContainsString('InvoiceStamp', $source);
        $this->assertStringNotContainsString('next_number', $source);
    }

    /**
     * Emisor fiscal de prueba: siempre el mismo número, con datos fiscales propios, y registra cada llamada.
     */
    private function fakeIssuer(string $number): object
    {
        $fake = new class($number) implements FiscalIssuer
        {
            /** @var list<array{int, int|null, string}> */
            public array $calls = [];

            public function __construct(private string $number) {}

            public function assign(Invoice $invoice, ?int $stampId, CarbonInterface $date): FiscalAssignment
            {
                $this->calls[] = [$invoice->id, $stampId, $date->toDateString()];

                return new FiscalAssignment(
                    number: $this->number,
                    attributes: [
                        'stamp_number' => '87654321',
                        'stamp_valid_from' => '2026-01-01',
                        'stamp_valid_until' => '2027-06-30',
                    ],
                    numberConflictMessage: "Número {$this->number} repetido (emisor de prueba).",
                );
            }
        };

        $this->app->instance(FiscalIssuer::class, $fake);

        return $fake;
    }
}
