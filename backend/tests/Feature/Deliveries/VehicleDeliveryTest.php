<?php

namespace Tests\Feature\Deliveries;

use App\Models\AuditLog;
use App\Models\Budget;
use App\Models\Reception;
use App\Models\Vehicle;
use App\Models\VehicleDelivery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesImages;
use Tests\Feature\Invoices\InvoiceTestCase;

class VehicleDeliveryTest extends InvoiceTestCase
{
    use MakesImages;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('tenant_private');

        $this->actingAsAdmin();
        $this->createStamp()->assertCreated();
    }

    /**
     * Recepción con una OT completada y facturada. $paid: monto a pagar
     * (null = el total de la factura, 0 = nada).
     *
     * @return array{reception_id: int, invoice: array}
     */
    private function invoicedReception(string $condition = 'cash', ?int $paid = null): array
    {
        $workOrder = $this->completedWorkOrder();
        $invoice = $this->generateInvoice($workOrder);

        $this->patchJson("/api/invoices/{$invoice['id']}", [
            'customer_tax_id' => '80012345-6',
            'condition' => $condition,
            'due_date' => $condition === 'credit' ? now()->addDays(30)->toDateString() : null,
        ])->assertOk();

        $invoice = $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');

        $amount = $paid ?? (int) $invoice['totals']['total'];

        if ($amount > 0) {
            $this->postJson("/api/invoices/{$invoice['id']}/payments", ['amount' => $amount, 'method' => 'cash'])->assertCreated();
        }

        return ['reception_id' => $workOrder['reception_id'], 'invoice' => $invoice];
    }

    private function payload(array $overrides = []): array
    {
        return [
            'final_mileage' => 46000,
            'fuel_level' => 'half',
            'received_by_name' => 'Ana Gomez',
            'received_by_document' => '1234567',
            'customer_accepted' => true,
            'observations' => 'Se entrega lavado.',
            ...$overrides,
        ];
    }

    private function deliver(int $receptionId, array $overrides = [])
    {
        return $this->postJson("/api/receptions/{$receptionId}/delivery", $this->payload($overrides));
    }

    public function test_paid_cash_invoice_allows_delivery(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();

        $reception = Reception::findOrFail($receptionId);
        $reception->update(['mileage' => 45000]);

        $delivery = $this->deliver($receptionId, ['signature' => UploadedFile::fake()->image('firma.png')])
            ->assertCreated()
            ->assertJsonPath('data.delivery_number', 'ENT-000001')
            ->assertJsonPath('data.status.value', 'delivered')
            ->assertJsonPath('data.final_mileage', 46000)
            ->assertJsonPath('data.received_by.name', 'Ana Gomez')
            ->assertJsonPath('data.customer_accepted', true)
            ->assertJsonPath('data.reception.status', 'delivered')
            ->assertJsonPath('data.vehicle.mileage', 46000)
            ->json('data');

        $this->assertSame(route('vehicle-deliveries.signature', $delivery['id']), $delivery['signature_url']);
        Storage::disk('tenant_private')->assertExists(VehicleDelivery::findOrFail($delivery['id'])->signature_path);

        $this->getJson("/api/vehicle-deliveries/{$delivery['id']}")->assertOk()->assertJsonPath('data.client.id', $reception->client_id);
        $this->getJson("/api/vehicle-deliveries?reception_id={$receptionId}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.client_name', trim("{$reception->client->first_name} {$reception->client->last_name}"));
        $this->getJson('/api/vehicle-deliveries?search=ENT-000001')->assertOk()->assertJsonCount(1, 'data');

        $this->deliver($receptionId)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'DELIVERY_ALREADY_REGISTERED');
    }

    public function test_signature_is_private_and_served_by_the_api_with_audit(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();
        $file = UploadedFile::fake()->image('firma.png', 200, 80);

        $delivery = $this->deliver($receptionId, ['signature' => $file])->assertCreated()->json('data');
        $path = VehicleDelivery::findOrFail($delivery['id'])->signature_path;

        // Sin copia en el disco público ni URL pública (P8).
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertStringNotContainsString('/storage/', $delivery['signature_url']);

        $user = $this->actingAsRole('recepcionista');

        $response = $this->get("/api/vehicle-deliveries/{$delivery['id']}/signature")->assertOk();
        $this->assertSame(Storage::disk('tenant_private')->get($path), $response->getContent());
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('inline', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $log = AuditLog::where('event', 'downloaded')->sole();
        $this->assertSame('vehicle_delivery', $log->auditable_type);
        $this->assertSame($delivery['id'], $log->auditable_id);
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame(['file' => 'signature', 'delivery_number' => 'ENT-000001'], $log->new_values);

        // El PDF lleva la firma sin dejar registro de vista.
        $this->get("/api/vehicle-deliveries/{$delivery['id']}/pdf")->assertOk();
        $this->assertSame(1, AuditLog::where('event', 'downloaded')->count());
    }

    public function test_signature_requires_the_delivery_show_permission(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();
        $delivery = $this->deliver($receptionId, ['signature' => UploadedFile::fake()->image('firma.png')])->assertCreated()->json('data');

        $this->actingAsMechanic();
        $this->getJson("/api/vehicle-deliveries/{$delivery['id']}/signature")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'FORBIDDEN');

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->getJson("/api/vehicle-deliveries/{$delivery['id']}/signature")
            ->assertUnauthorized();

        $this->assertSame(0, AuditLog::where('event', 'downloaded')->count());
    }

    public function test_signature_not_found_without_signature_or_file(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();
        $withoutSignature = $this->deliver($receptionId)->assertCreated()->json('data');

        $this->assertNull($withoutSignature['signature_url']);
        $this->getJson("/api/vehicle-deliveries/{$withoutSignature['id']}/signature")
            ->assertNotFound()
            ->assertJsonPath('error_code', 'DELIVERY_SIGNATURE_NOT_FOUND');

        ['reception_id' => $otherReceptionId] = $this->invoicedReception();
        $delivery = $this->deliver($otherReceptionId, ['signature' => UploadedFile::fake()->image('firma.png')])->assertCreated()->json('data');
        Storage::disk('tenant_private')->delete(VehicleDelivery::findOrFail($delivery['id'])->signature_path);

        $this->getJson("/api/vehicle-deliveries/{$delivery['id']}/signature")
            ->assertNotFound()
            ->assertJsonPath('error_code', 'DELIVERY_SIGNATURE_NOT_FOUND');

        $this->assertSame(0, AuditLog::where('event', 'downloaded')->count());
    }

    public function test_cash_invoice_must_be_fully_paid(): void
    {
        ['reception_id' => $unpaid] = $this->invoicedReception('cash', 0);
        $this->deliver($unpaid)->assertStatus(422)->assertJsonPath('error_code', 'DELIVERY_INVOICE_NOT_PAID');

        ['reception_id' => $partial] = $this->invoicedReception('cash', 1000);
        $this->deliver($partial)->assertStatus(422)->assertJsonPath('error_code', 'DELIVERY_INVOICE_NOT_PAID');

        $this->assertSame(0, VehicleDelivery::count());
    }

    public function test_credit_invoice_allows_delivery_with_balance(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception('credit', 0);

        $this->deliver($receptionId)->assertCreated()->assertJsonPath('data.status.value', 'delivered');
    }

    public function test_work_orders_must_be_completed_and_invoiced(): void
    {
        // Sin OT.
        $budgetId = $this->createBudgetWithItems([['type' => 'labor', 'description' => 'Trabajo', 'quantity' => 1, 'unit_price' => 1000]]);
        $receptionId = Budget::findOrFail($budgetId)->reception_id;
        $this->deliver($receptionId)->assertStatus(422)->assertJsonPath('error_code', 'DELIVERY_WITHOUT_COMPLETED_WORK_ORDER');

        // OT abierta.
        $this->approveBudget($budgetId);
        $workOrder = $this->createWorkOrder($budgetId);
        $this->deliver($workOrder['reception_id'])->assertStatus(422)->assertJsonPath('error_code', 'DELIVERY_WORK_ORDERS_OPEN');

        // OT completada sin factura y con factura en borrador.
        $completed = $this->completedWorkOrder();
        $this->deliver($completed['reception_id'])->assertStatus(422)->assertJsonPath('error_code', 'DELIVERY_WORK_ORDER_NOT_INVOICED');

        $this->generateInvoice($completed);
        $this->deliver($completed['reception_id'])->assertStatus(422)->assertJsonPath('error_code', 'DELIVERY_WORK_ORDER_NOT_INVOICED');
    }

    public function test_delivery_validation(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();

        $this->postJson("/api/receptions/{$receptionId}/delivery", [])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['final_mileage', 'received_by_name', 'received_by_document', 'customer_accepted']);

        $this->deliver($receptionId, ['customer_accepted' => false])->assertJsonValidationErrors(['customer_accepted']);
        $this->deliver($receptionId, ['fuel_level' => 'lleno'])->assertJsonValidationErrors(['fuel_level']);
        $this->deliver($receptionId, ['final_mileage' => -1])->assertJsonValidationErrors(['final_mileage']);
        $this->deliver($receptionId, ['received_by_name' => 'Ana 123'])->assertJsonValidationErrors(['received_by_name']);
        $this->deliver($receptionId, ['signature' => UploadedFile::fake()->create('firma.pdf', 10, 'application/pdf')])
            ->assertJsonValidationErrors(['signature']);

        Reception::whereKey($receptionId)->update(['mileage' => 50000]);

        $this->deliver($receptionId, ['final_mileage' => 49000])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'DELIVERY_MILEAGE_BELOW_RECEPTION');

        $this->deliver($receptionId, ['received_by_document' => 'RUC 800!'])->assertJsonValidationErrors(['received_by_document']);

        $this->deliver($receptionId, ['final_mileage' => 50000])->assertCreated();
    }

    public function test_vehicle_mileage_only_moves_forward(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();
        $vehicleId = Reception::findOrFail($receptionId)->vehicle_id;

        Vehicle::whereKey($vehicleId)->update(['mileage' => 60000]);

        $this->deliver($receptionId, ['final_mileage' => 46000])->assertCreated();

        $this->assertSame(60000, Vehicle::findOrFail($vehicleId)->mileage);
    }

    public function test_cancelling_restores_the_reception(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();

        $delivery = $this->deliver($receptionId)->assertCreated()->json('data');

        $this->postJson("/api/vehicle-deliveries/{$delivery['id']}/cancel", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->postJson("/api/vehicle-deliveries/{$delivery['id']}/cancel", ['reason' => 'Se registró por error', 'reason_code' => 'data_entry_error'])
            ->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Se registró por error')
            ->assertJsonPath('data.cancellation_reason_code.value', 'data_entry_error')
            // Vuelve a su estado anterior: terminada (todas sus OT completadas), lista para entregar.
            ->assertJsonPath('data.reception.status', 'completed');

        $this->postJson("/api/vehicle-deliveries/{$delivery['id']}/cancel", ['reason' => 'Otra vez'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'DELIVERY_NOT_CANCELLABLE');

        // Se puede volver a entregar; el número anulado no se reutiliza.
        $this->deliver($receptionId)->assertCreated()->assertJsonPath('data.delivery_number', 'ENT-000002');

        $this->getJson('/api/vehicle-deliveries?status=cancelled')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_cancelling_is_blocked_when_the_vehicle_has_another_open_reception(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();

        $delivery = $this->deliver($receptionId)->assertCreated()->json('data');
        $delivered = Reception::findOrFail($receptionId);

        // El vehículo vuelve a ingresar al taller.
        $returned = Reception::create([
            'client_id' => $delivered->client_id,
            'vehicle_id' => $delivered->vehicle_id,
            'reception_date' => now()->toDateString(),
        ]);

        $this->postJson("/api/vehicle-deliveries/{$delivery['id']}/cancel", ['reason' => 'Se registró por error'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'DELIVERY_VEHICLE_HAS_OPEN_RECEPTION');

        // Nada cambió: la entrega sigue vigente y la recepción entregada.
        $this->assertSame('delivered', VehicleDelivery::findOrFail($delivery['id'])->status->value);
        $this->assertSame('delivered', $delivered->fresh()->status->value);

        // Cancelada la nueva recepción, la entrega se puede anular.
        $returned->update(['status' => 'cancelled']);

        $this->postJson("/api/vehicle-deliveries/{$delivery['id']}/cancel", ['reason' => 'Se registró por error'])
            ->assertOk()
            // Vuelve a su estado anterior: terminada (todas sus OT completadas), lista para entregar.
            ->assertJsonPath('data.reception.status', 'completed');
    }

    public function test_deliveries_are_immutable(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();
        $delivery = VehicleDelivery::findOrFail($this->deliver($receptionId)->json('data.id'));

        $this->expectExceptionMessage('solo puede anularse');

        $delivery->update(['final_mileage' => 1]);
    }

    public function test_mechanic_cannot_manage_deliveries(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();

        $this->actingAsMechanic();

        $this->deliver($receptionId)->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
        $this->getJson('/api/vehicle-deliveries')->assertForbidden();
    }

    /**
     * C1 (historial 2.118): la firma se guarda re-codificada, sin metadatos y sin achicar.
     */
    public function test_the_signature_is_recoded_without_metadata(): void
    {
        ['reception_id' => $receptionId] = $this->invoicedReception();

        $delivery = $this->deliver($receptionId, ['signature' => $this->jpegWithExif('firma.jpg', 600, 200)])->assertCreated()->json('data');

        $stored = Storage::disk('tenant_private')->get(VehicleDelivery::findOrFail($delivery['id'])->signature_path);
        $this->assertStringNotContainsString(self::EXIF_SECRET, $stored);
        $this->assertSame([600, 200], array_slice(getimagesizefromstring($stored), 0, 2));
    }
}
