<?php

namespace Tests\Feature\Invoices;

use App\Models\Establishment;
use Illuminate\Support\Facades\View;

/**
 * Establecimientos con dirección propia (FAC-08, historial 2.168; N-2.3, historial 2.160). La factura emitida desde un
 * establecimiento registrado copia su dirección y su ciudad; la casa matriz no se registra y la factura no copia
 * dirección propia. Editar el establecimiento no cambia lo emitido. Usan los permisos de los timbrados.
 */
class EstablishmentTest extends InvoiceTestCase
{
    private const BRANCH = ['code' => '002', 'name' => 'Sucursal San Lorenzo', 'address' => 'Ruta 2 Km 15', 'city' => 'San Lorenzo'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
        $this->patchJson('/api/system-settings/workshop', [
            'company_address' => 'Av. España 123',
            'company_city' => 'Asunción',
        ])->assertOk();
    }

    private function issueFrom(string $establishment): array
    {
        $this->createStamp(['establishment' => $establishment])->assertCreated();
        $invoice = $this->readyInvoice();

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    /**
     * Datos que recibe la vista del PDF de la factura y su HTML.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function pdf(int $invoiceId): array
    {
        $data = null;
        View::composer('pdf.invoice', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $this->get("/api/invoices/{$invoiceId}/pdf")->assertOk();

        return [$data, view('pdf.invoice', $data)->render()];
    }

    public function test_the_administrator_registers_lists_and_edits_establishments(): void
    {
        $created = $this->postJson('/api/establishments', self::BRANCH)->assertCreated()->json('data');
        $this->assertSame('002', $created['code']);
        $this->assertSame('Ruta 2 Km 15', $created['address']);

        $this->postJson('/api/establishments', ['code' => '003', 'address' => 'Mcal. López 900'])
            ->assertCreated()
            ->assertJsonPath('data.name', null)
            ->assertJsonPath('data.city', null);

        $this->assertSame(['002', '003'], collect($this->getJson('/api/establishments')->assertOk()->json('data'))->pluck('code')->all());

        $this->patchJson("/api/establishments/{$created['id']}", ['address' => 'Ruta 2 Km 16', 'city' => null])
            ->assertOk()
            ->assertJsonPath('data.address', 'Ruta 2 Km 16')
            ->assertJsonPath('data.city', null)
            ->assertJsonPath('data.code', '002');

        $this->assertDatabaseHas('audit_logs', ['auditable_type' => 'establishment', 'auditable_id' => $created['id'], 'event' => 'updated']);
    }

    public function test_the_code_is_unique_has_three_digits_and_is_fixed_and_the_address_is_required(): void
    {
        $created = $this->postJson('/api/establishments', self::BRANCH)->assertCreated()->json('data');

        $this->postJson('/api/establishments', self::BRANCH)
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonPath('errors.code.0', 'El establecimiento ya está registrado.');

        $this->postJson('/api/establishments', ['code' => '02', 'address' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code', 'address']);

        $this->patchJson("/api/establishments/{$created['id']}", ['code' => '004'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'El código del establecimiento no se puede cambiar.');

        $this->patchJson("/api/establishments/{$created['id']}", ['address' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address']);

        $this->assertSame('002', Establishment::sole()->code);
    }

    public function test_the_cashier_only_lists_and_the_other_roles_have_no_access(): void
    {
        $establishment = Establishment::create(self::BRANCH);

        $this->actingAsRole('cajero');
        $this->getJson('/api/establishments')->assertOk();
        $this->postJson('/api/establishments', [...self::BRANCH, 'code' => '005'])->assertForbidden();
        $this->patchJson("/api/establishments/{$establishment->id}", ['address' => 'Otra'])->assertForbidden();

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/establishments')->assertForbidden();
            $this->postJson('/api/establishments', [...self::BRANCH, 'code' => '005'])->assertForbidden();
            $this->patchJson("/api/establishments/{$establishment->id}", ['address' => 'Otra'])->assertForbidden();
        }

        $this->assertSame('Ruta 2 Km 15', $establishment->fresh()->address);
    }

    public function test_an_invoice_from_a_registered_establishment_copies_its_address_and_keeps_it(): void
    {
        $this->postJson('/api/establishments', self::BRANCH)->assertCreated();
        $invoice = $this->issueFrom('002');

        $this->assertStringStartsWith('002-001-', $invoice['number']);
        $this->assertSame('Av. España 123', $invoice['issuer']['address']);
        $this->assertSame('Ruta 2 Km 15', $invoice['issuer']['establishment_address']);
        $this->assertSame('San Lorenzo', $invoice['issuer']['establishment_city']);

        [, $html] = $this->pdf($invoice['id']);
        $this->assertStringContainsString('Establecimiento 002: Ruta 2 Km 15 – San Lorenzo', $html);
        $this->assertStringContainsString('Av. España 123', $html);

        // El establecimiento se muda: la factura emitida conserva la dirección de su emisión.
        $this->patchJson('/api/establishments/'.Establishment::sole()->id, ['address' => 'Ruta 1 Km 30', 'city' => 'Capiatá'])->assertOk();

        $shown = $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()->json('data');
        $this->assertSame('Ruta 2 Km 15', $shown['issuer']['establishment_address']);
        $this->assertSame('San Lorenzo', $shown['issuer']['establishment_city']);

        [$data, $html] = $this->pdf($invoice['id']);
        $this->assertSame('Ruta 2 Km 15', $data['company']['establishment_address']);
        $this->assertStringNotContainsString('Ruta 1 Km 30', $html);
    }

    public function test_the_head_office_is_not_registered_and_the_invoice_copies_no_establishment_address(): void
    {
        $this->postJson('/api/establishments', self::BRANCH)->assertCreated();
        $invoice = $this->issueFrom('001');

        $this->assertNull($invoice['issuer']['establishment_address']);
        $this->assertNull($invoice['issuer']['establishment_city']);

        [, $html] = $this->pdf($invoice['id']);
        $this->assertStringNotContainsString('Establecimiento', $html);
        $this->assertStringNotContainsString('Ruta 2 Km 15', $html);
    }

    public function test_the_stamp_shows_its_registered_establishment(): void
    {
        $this->postJson('/api/establishments', self::BRANCH)->assertCreated();
        $this->createStamp(['establishment' => '002'])->assertCreated();
        $this->createStamp(['establishment' => '001', 'stamp_number' => '87654321'])->assertCreated();

        $stamps = collect($this->getJson('/api/invoice-stamps')->assertOk()->json('data'))->keyBy('establishment');

        $this->assertSame('Sucursal San Lorenzo', $stamps['002']['establishment_detail']['name']);
        $this->assertSame('Ruta 2 Km 15', $stamps['002']['establishment_detail']['address']);
        $this->assertNull($stamps['001']['establishment_detail']);
    }
}
