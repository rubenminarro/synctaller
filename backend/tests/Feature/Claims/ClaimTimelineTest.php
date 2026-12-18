<?php

namespace Tests\Feature\Claims;

use App\Enums\ClaimTimelineCategory;
use App\Models\Claim;
use App\Models\ClaimDocument;
use App\Models\Insurer;
use App\Models\InvoiceStamp;
use App\Models\Reception;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Línea de tiempo del siniestro (SIN-04, reglas 6.47): eventos derivados de los datos existentes, del más reciente al
 * más antiguo, cada categoría con su permiso.
 */
class ClaimTimelineTest extends ClaimTestCase
{
    /**
     * Ejemplo 1 completo: etapa, documento dado de baja, reparto confirmado, factura a la aseguradora y al dueño
     * emitidas, pago del dueño, entrega (cierra el siniestro) y entrega anulada (lo reabre).
     *
     * @return array{0: Claim, 1: array, 2: array, 3: array}
     */
    private function fullClaim(): array
    {
        // Mediodía: los pasos se separan por minutos sin cambiar de día.
        $this->travelTo(today()->setTime(12, 0));
        $this->actingAsAdmin();
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }
        [$workOrder, , $claim] = $this->completedClaimWorkOrder();

        $this->postJson("/api/claims/{$claim->id}/stages", ['stage' => 'repair', 'waiting_on' => 'supplier'])->assertCreated();

        $document = ClaimDocument::create([
            'claim_id' => $claim->id, 'type' => 'loss_report', 'original_name' => 'denuncia.pdf', 'path' => 'claims/x.pdf',
            'mime' => 'application/pdf', 'size' => 10, 'sha256' => str_repeat('a', 64), 'uploaded_by' => User::firstOrFail()->id,
        ]);
        $this->deleteJson("/api/claims/{$claim->id}/documents/{$document->id}", ['reason' => 'Duplicado.'])->assertOk();

        $allocation = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $allocation['id'], 'confirm'))->assertOk();
        $insurerClientId = Insurer::findOrFail($claim->insurer_id)->client_id;
        $ownerClientId = Reception::findOrFail($workOrder['reception_id'])->client_id;
        $insurerInvoice = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => $insurerClientId])->assertCreated()->json('data');
        $ownerInvoice = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => $ownerClientId])->assertCreated()->json('data');
        foreach ([$insurerInvoice, $ownerInvoice] as $invoice) {
            $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk();
        }
        $this->postJson("/api/invoices/{$ownerInvoice['id']}/payments", ['amount' => 1067000, 'method' => 'cash', 'amount_received' => 1067000])->assertCreated();

        $this->travel(1)->minutes();
        Reception::whereKey($workOrder['reception_id'])->update(['mileage' => 45000]);
        $delivery = $this->postJson("/api/receptions/{$workOrder['reception_id']}/delivery", [
            'final_mileage' => 46000, 'fuel_level' => 'half', 'received_by_name' => 'Ana Gomez',
            'received_by_document' => '1234567', 'customer_accepted' => true,
        ])->assertCreated()->json('data');
        $this->travel(1)->minutes();
        $this->postJson("/api/vehicle-deliveries/{$delivery['id']}/cancel", ['reason' => 'Se registró por error.'])->assertOk();

        return [$claim->refresh(), $workOrder, $insurerInvoice, $ownerInvoice];
    }

    private function events(Claim $claim): array
    {
        return $this->getJson("/api/claims/{$claim->id}/timeline")->assertOk()->json('data.events');
    }

    private function event(array $events, string $type): array
    {
        $found = collect($events)->firstWhere('type', $type);
        $this->assertNotNull($found, "Falta el evento {$type}.");

        return $found;
    }

    public function test_the_timeline_gathers_every_category_newest_first(): void
    {
        [$claim, $workOrder, $insurerInvoice, $ownerInvoice] = $this->fullClaim();

        $response = $this->getJson("/api/claims/{$claim->id}/timeline")->assertOk();
        $this->assertSame(array_column(ClaimTimelineCategory::cases(), 'value'), collect($response->json('data.categories'))->pluck('value')->all());
        $events = $response->json('data.events');
        $types = collect($events)->pluck('type');

        foreach (['claim_loss', 'claim_created', 'claim_closed', 'claim_reopened', 'stage_started', 'budget_created', 'budget_approved',
            'authorization_registered', 'document_uploaded', 'document_deleted', 'work_order_started', 'work_order_completed',
            'allocation_confirmed', 'invoice_issued', 'payment_registered'] as $type) {
            $this->assertTrue($types->contains($type), "Falta el evento {$type}.");
        }

        // Regla 4 y P-5: del más reciente al más antiguo; lo primero es la reapertura y lo último, la fecha del siniestro.
        $this->assertSame('claim_reopened', $events[0]['type']);
        $this->assertSame('claim_loss', collect($events)->last()['type']);
        $this->assertNull($this->event($events, 'claim_loss')['occurred_at']);
        $keys = collect($events)->pluck('occurred_on')->all();
        $sorted = $keys;
        rsort($sorted);
        $this->assertSame($sorted, $keys);

        // El pago (solo fecha) se registró después de emitir la factura: dentro del día va antes (regla 4).
        $index = fn (string $key) => collect($events)->search(fn ($e) => $e['key'] === $key);
        $payment = $this->event($events, 'payment_registered');
        $this->assertNull($payment['occurred_at']);
        $this->assertLessThan($index("invoice-{$ownerInvoice['id']}-issued"), $index($payment['key']));

        // Cierre y reapertura por la entrega (regla 3): automáticos; el cierre queda marcado.
        $closed = $this->event($events, 'claim_closed');
        $this->assertTrue($closed['automatic']);
        $this->assertTrue($closed['voided']);
        $this->assertSame('delivery', $closed['link']['kind']);
        $this->assertSame('Se registró por error.', $this->event($events, 'claim_reopened')['reason']);

        // P-4: el documento dado de baja deja el alta marcada y la baja con su motivo.
        $this->assertTrue($this->event($events, 'document_uploaded')['voided']);
        $this->assertSame('Dado de baja', $this->event($events, 'document_uploaded')['voided_label']);
        $this->assertSame('Duplicado.', $this->event($events, 'document_deleted')['reason']);

        // P-6: importes con la indicación del IVA.
        $authorization = $this->event($events, 'authorization_registered');
        $this->assertSame('1800000.00', $authorization['amount']);
        $this->assertFalse($authorization['amount_includes_tax']);
        $this->assertStringContainsString('Pintura (No cubierta: Daño preexistente)', $authorization['description']);
        $invoice = collect($events)->firstWhere('key', "invoice-{$insurerInvoice['id']}-issued");
        $this->assertSame('1980000.00', $invoice['amount']);
        $this->assertTrue($invoice['amount_includes_tax']);
        $this->assertStringStartsWith('A la aseguradora', $invoice['description']);
        $this->assertSame(['kind' => 'invoice', 'id' => $insurerInvoice['id']], $invoice['link']);
        $this->assertSame('1067000.00', $payment['amount']);
        $this->assertSame(['kind' => 'work_order', 'id' => $workOrder['id']], $this->event($events, 'allocation_confirmed')['link']);
        $this->assertNotNull($this->event($events, 'stage_started')['user_name']);
    }

    public function test_voided_documents_show_the_cancellation_with_its_reason(): void
    {
        [$claim, , , $ownerInvoice] = $this->fullClaim();
        $paymentId = DB::table('payments')->where('invoice_id', $ownerInvoice['id'])->value('id');
        $this->travel(1)->minutes();
        $this->postJson("/api/payments/{$paymentId}/cancel", ['reason' => 'Monto equivocado.', 'reason_code' => 'wrong_data'])->assertOk();

        $events = $this->events($claim);
        $this->assertTrue($this->event($events, 'payment_registered')['voided']);
        $this->assertSame('Anulado', $this->event($events, 'payment_registered')['voided_label']);
        $cancelled = $this->event($events, 'payment_cancelled');
        $this->assertSame('Datos o monto equivocados · Monto equivocado.', $cancelled['reason']);
        $this->assertSame('payment_cancelled', $events[0]['type']);
    }

    public function test_a_cancelled_claim_closes_its_stage_automatically(): void
    {
        $this->actingAsAdmin();
        $claim = Claim::findOrFail($this->postJson('/api/claims', $this->claimBody($this->openReception()->id, $this->insurer()))->assertCreated()->json('data.id'));
        $this->postJson("/api/claims/{$claim->id}/stages", ['stage' => 'inspection'])->assertCreated();
        $this->travel(1)->minutes();
        $this->postJson("/api/claims/{$claim->id}/cancel", ['reason' => 'La aseguradora rechazó la cobertura.'])->assertOk();

        // La cancelación y el cierre de la etapa ocurren en el mismo momento: los dos van arriba.
        $events = $this->events($claim);
        $this->assertEqualsCanonicalizing(['claim_cancelled', 'stage_ended'], [$events[0]['type'], $events[1]['type']]);
        $this->assertSame('La aseguradora rechazó la cobertura.', $this->event($events, 'claim_cancelled')['reason']);
        $ended = $this->event($events, 'stage_ended');
        $this->assertTrue($ended['automatic']);
        $this->assertNull($ended['user_name']);
        $this->assertSame('Siniestro cancelado', $ended['description']);
        // Sin entregas, sin OT y sin facturas: nada de eso aparece.
        $this->assertFalse(collect($events)->contains('category.value', 'invoice'));
    }

    public function test_each_category_follows_its_permission(): void
    {
        [$claim] = $this->fullClaim();

        foreach (['recepcionista', 'jefe-taller', 'cajero'] as $role) {
            $user = $this->actingAsRole($role);
            $data = $this->getJson("/api/claims/{$claim->id}/timeline")->assertOk()->json('data');
            $expected = collect(ClaimTimelineCategory::cases())->filter(fn ($c) => $user->can($c->permission()))->pluck('value')->values()->all();

            $this->assertSame($expected, collect($data['categories'])->pluck('value')->all(), $role);
            $this->assertSame([], collect($data['events'])->pluck('category.value')->unique()->diff($expected)->values()->all(), $role);

            foreach ($data['events'] as $event) {
                $permission = match ($event['link']['kind'] ?? null) {
                    'budget' => 'budgets.show',
                    'invoice' => 'invoices.show',
                    'delivery' => 'vehicle-deliveries.show',
                    'work_order' => 'work-orders.show',
                    default => null,
                };
                if ($permission) {
                    $this->assertTrue($user->can($permission), "{$role}: enlace {$event['key']} sin {$permission}.");
                }
            }
        }

        // El cajero ve la facturación y los pagos.
        $this->actingAsRole('cajero');
        $events = collect($this->events($claim));
        $this->assertTrue($events->contains('category.value', 'invoice'));
        $this->assertTrue($events->contains('category.value', 'payment'));

        $this->actingAsMechanic();
        $this->getJson("/api/claims/{$claim->id}/timeline")->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
        $this->actingAsRole('deposito');
        $this->getJson("/api/claims/{$claim->id}/timeline")->assertForbidden();
    }

    public function test_the_number_of_queries_does_not_grow_with_the_events(): void
    {
        [$claim, , , $ownerInvoice] = $this->fullClaim();

        $count = function () use ($claim) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson("/api/claims/{$claim->id}/timeline")->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $before = $count();
        $this->postJson("/api/claims/{$claim->id}/stages", ['stage' => 'billing'])->assertCreated();
        $this->postJson("/api/claims/{$claim->id}/stages", ['stage' => 'quote'])->assertCreated();

        $this->assertSame($before, $count());
    }

    public function test_an_unknown_claim_is_not_found(): void
    {
        $this->actingAsAdmin();
        $this->getJson('/api/claims/999999/timeline')->assertNotFound()->assertJsonPath('error_code', 'RESOURCE_NOT_FOUND');
    }
}
