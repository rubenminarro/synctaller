<?php

namespace Tests\Feature\Claims;

use App\Models\Client;
use App\Models\Insurer;
use App\Models\Reception;

/**
 * Anticipos en una OT de siniestro (COB-08, reglas 6.54, regla 22 del diseño): el del dueño solo se descuenta de la
 * factura del dueño desde el reparto, nunca de la de la aseguradora; y una factura de anticipo al contado con saldo
 * frena la entrega (regla 18).
 */
class AdvanceAllocationTest extends ClaimTestCase
{
    public function test_the_owner_advance_is_deducted_only_from_the_owner_invoice_and_blocks_delivery_until_paid(): void
    {
        $this->actingAsAdmin();
        $this->createStamp()->assertCreated();
        [$workOrder, , $claim] = $this->completedClaimWorkOrder();
        $insurerClientId = Insurer::findOrFail($claim->insurer_id)->client_id;
        $ownerClientId = Reception::findOrFail($workOrder['reception_id'])->client_id;
        $url = "/api/work-orders/{$workOrder['id']}/advance-invoices";

        // Responsables: el dueño y la aseguradora; otro cliente, no.
        $stranger = Client::create(['document_number' => 'QA-ADV-'.self::uniqueDigits(), 'first_name' => 'Otro', 'last_name' => 'Cliente', 'phone' => '0981000000', 'email' => 'qa-adv2@example.com']);
        $this->postJson($url, ['client_id' => $stranger->id, 'amount' => 1000])->assertUnprocessable()->assertJsonPath('error_code', 'ADVANCE_INVOICE_NOT_ALLOWED');
        $clients = array_column($this->getJson("/api/work-orders/{$workOrder['id']}")->json('data.advance_clients'), 'id');
        sort($clients);
        $expected = [$insurerClientId, $ownerClientId];
        sort($expected);
        $this->assertSame($expected, $clients);

        $advance = $this->postJson($url, ['client_id' => $ownerClientId, 'amount' => 110000])->assertCreated()->json('data');
        $this->patchJson("/api/invoices/{$advance['id']}", ['customer_tax_id' => '80012345-6'])->assertOk();
        $advance = $this->postJson("/api/invoices/{$advance['id']}/issue")->assertOk()->json('data');

        $allocation = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $allocation['id'], 'confirm'))->assertOk();

        // La de la aseguradora no descuenta el anticipo del dueño (C1-D03).
        $insurer = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => $insurerClientId])
            ->assertCreated()->assertJsonPath('data.totals.total', '1980000.00')->json('data');
        $this->assertSame([], collect($insurer['items'])->whereNotNull('advance_invoice')->all());

        // La del dueño va por la diferencia: 1.067.000 − 110.000.
        $owner = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => $ownerClientId])
            ->assertCreated()->assertJsonPath('data.totals.total', '957000.00')->json('data');
        $this->assertSame($advance['id'], collect($owner['items'])->whereNotNull('advance_invoice')->first()['advance_invoice']['id']);

        // El reparto queda facturado entero: la línea del anticipo no cuenta como facturado de una porción.
        $this->postJson("/api/invoices/{$insurer['id']}/issue")->assertOk();
        $this->postJson("/api/invoices/{$owner['id']}/issue")->assertOk();
        $this->postJson("/api/invoices/{$owner['id']}/payments", ['amount' => 957000, 'method' => 'cash'])->assertCreated();

        // El anticipo al contado sin cobrar frena la entrega (regla 18).
        Reception::whereKey($workOrder['reception_id'])->update(['mileage' => 45000]);
        $delivery = fn () => $this->postJson("/api/receptions/{$workOrder['reception_id']}/delivery", [
            'final_mileage' => 46000, 'fuel_level' => 'half', 'received_by_name' => 'Ana Gomez',
            'received_by_document' => '1234567', 'customer_accepted' => true,
        ]);
        $delivery()->assertStatus(422)->assertJsonPath('error_code', 'DELIVERY_INVOICE_NOT_PAID')
            ->assertJsonPath('message', fn (string $message) => str_contains($message, $advance['number']));

        $this->postJson("/api/invoices/{$advance['id']}/payments", ['amount' => 110000, 'method' => 'cash'])->assertCreated();
        $delivery()->assertCreated();

        // El resumen del siniestro suma el anticipo y la final neta: lo facturado al dueño es su parte entera.
        $summary = $this->getJson("/api/claims/{$claim->id}/summary")->assertOk()->json('data.billing');
        $customer = collect($summary['by_recipient'])->firstWhere('recipient_type', 'customer');
        $this->assertSame('1067000.00', $customer['net_invoiced']);
        $this->assertSame(['advance', 'standard'], collect($summary['invoices'])->where('recipient_type', 'customer')->pluck('kind')->sort()->values()->all());
    }
}
