<?php

namespace Tests\Feature\Collections;

use App\Enums\InternalNotificationType;
use App\Models\Claim;
use App\Models\Insurer;
use App\Models\InvoiceStamp;
use App\Models\Reception;
use App\Services\CollectionService;
use Tests\Feature\Claims\ClaimTestCase;

/**
 * Cobranza por aseguradora (ASE-02, docs/diseno-ase.md, reglas 8 a 12): las gestiones de COB-06 con el cliente de la
 * aseguradora, el siniestro de su factura, el filtro por tipo de destinatario (también con la aseguradora eliminada) y el
 * recordatorio que enlaza a la ficha de la aseguradora.
 */
class InsurerCollectionTest extends ClaimTestCase
{
    /**
     * Facturas emitidas del Ejemplo 1: la de la aseguradora (por el reparto del siniestro) y la del dueño.
     *
     * @return array{0: Insurer, 1: array, 2: array, 3: Claim} aseguradora, su factura, la del dueño y el siniestro
     */
    private function invoicedExample(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        [$workOrder, , $claim] = $this->completedClaimWorkOrder();
        $insurer = Insurer::findOrFail($claim->insurer_id);
        $allocation = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $allocation['id'], 'confirm'))->assertOk();

        $invoices = [];
        foreach ([$insurer->client_id, Reception::findOrFail($workOrder['reception_id'])->client_id] as $clientId) {
            $id = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => $clientId])->assertCreated()->json('data.id');
            $invoices[] = $this->postJson("/api/invoices/{$id}/issue")->assertOk()->json('data');
        }

        return [$insurer, ...$invoices, $claim];
    }

    private function register(int $clientId, array $extra = []): array
    {
        return $this->postJson('/api/collection-actions', [
            'client_id' => $clientId,
            'channel' => 'email',
            'result' => 'contacted',
            ...$extra,
        ])->assertCreated()->json('data');
    }

    public function test_an_insurer_action_shows_the_claim_of_its_invoice_and_the_insurer(): void
    {
        $this->actingAsAdmin();
        [$insurer, $insurerInvoice, , $claim] = $this->invoicedExample();
        $plate = Reception::with('vehicle')->findOrFail($claim->reception_id)->vehicle->plate;

        $action = $this->register($insurer->client_id, ['invoice_id' => $insurerInvoice['id'], 'contact_name' => 'Facturación']);

        $this->assertSame(['id' => $insurer->id, 'code' => $insurer->code], $action['client']['insurer']);
        $this->assertSame([
            'id' => $claim->id,
            'code' => $claim->code,
            'claim_number' => $claim->claim_number,
            'plate' => $plate,
        ], $action['invoice']['claim']);

        $this->getJson("/api/collection-actions?client_id={$insurer->client_id}")
            ->assertOk()
            ->assertJsonPath('data.0.invoice.claim.code', $claim->code)
            ->assertJsonPath('data.0.client.insurer.id', $insurer->id);

        // Sin factura: por la deuda total; la gestión de un cliente común no trae aseguradora.
        $this->assertNull($this->register($insurer->client_id)['invoice']);
    }

    public function test_the_list_filters_by_recipient_type(): void
    {
        $this->actingAsAdmin();
        [$insurer, , $ownerInvoice] = $this->invoicedExample();
        $insurerAction = $this->register($insurer->client_id);
        $ownerAction = $this->register($ownerInvoice['client_id'], ['invoice_id' => $ownerInvoice['id']]);

        $this->assertNull($ownerAction['client']['insurer']);

        $ids = fn (string $query) => collect($this->getJson("/api/collection-actions?{$query}")->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$insurerAction['id']], $ids('recipient_type=insurer'));
        $this->assertSame([$ownerAction['id']], $ids('recipient_type=customer'));
        $this->assertEqualsCanonicalizing([$insurerAction['id'], $ownerAction['id']], $ids('per_page=50'));

        // Eliminada la aseguradora, sus gestiones siguen siendo de una aseguradora (como reports/receivables).
        $insurer->delete();
        $this->assertSame([$insurerAction['id']], $ids('recipient_type=insurer'));

        $this->getJson('/api/collection-actions?recipient_type=other')
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['recipient_type']);
    }

    public function test_the_follow_up_reminder_of_an_insurer_links_to_the_insurer(): void
    {
        $admin = $this->actingAsAdmin();
        [$insurer] = $this->invoicedExample();
        $this->register($insurer->client_id, ['next_contact_date' => now()->toDateString()]);
        $service = app(CollectionService::class);

        $this->assertSame(1, $service->followUpReminders());
        $notification = $admin->fresh()->notifications()->where('type', InternalNotificationType::COLLECTION_FOLLOW_UP->value)->sole();
        $this->assertSame(['type' => 'insurer', 'id' => $insurer->id, 'code' => $insurer->code], $notification->data['subject']);

        // Con la aseguradora eliminada, el enlace vuelve a la ficha del cliente.
        $insurer->delete();
        $this->register($insurer->client_id, ['next_contact_date' => now()->toDateString()]);
        $this->assertSame(1, $service->followUpReminders());
        $latest = $admin->fresh()->notifications()->where('type', InternalNotificationType::COLLECTION_FOLLOW_UP->value)->get()->firstWhere('data.subject.type', 'client');
        $this->assertSame(['type' => 'client', 'id' => $insurer->client_id, 'code' => null], $latest->data['subject']);
    }
}
