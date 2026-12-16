<?php

namespace Tests\Feature\Invoices;

use App\Models\InvoiceStamp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Historial de la factura (FAC-06, historial 2.166): una línea de tiempo desde la auditoría con la factura y lo que
 * cuelga de ella, con resúmenes y campos en español, sin datos técnicos, paginada y con su propio permiso.
 */
class InvoiceHistoryTest extends InvoiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tenant_private');
    }

    private function history(array $invoice, int $page = 1)
    {
        return $this->getJson("/api/invoices/{$invoice['id']}/history?page={$page}");
    }

    /**
     * Factura emitida a crédito por el administrador.
     */
    private function issuedCreditInvoice(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoice = $this->readyInvoice();
        $this->patchJson("/api/invoices/{$invoice['id']}", [
            'condition' => 'credit',
            'due_date' => now()->addDays(30)->toDateString(),
        ])->assertOk();

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    private function pdf(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'hist');
        file_put_contents($path, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << >>\n%%EOF\n");

        return new UploadedFile($path, 'nota.pdf', null, null, true);
    }

    private function creditNote(array $invoice): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [
            'number' => '001-001-'.random_int(1000000, 9999999),
            'stamp_number' => '12345678',
            'issue_date' => now()->toDateString(),
            'reason' => 'Descuento acordado.',
            'reason_code' => 'discount',
            'items' => [['invoice_item_id' => $this->item($invoice, 'Tornillos')['id'], 'amount' => 1000]],
        ])->assertCreated()->json('data');
    }

    /**
     * @return array<int, string>
     */
    private function summaries(array $invoice): array
    {
        $summaries = [];
        $page = 1;

        do {
            $response = $this->history($invoice, $page)->assertOk();
            $summaries = [...$summaries, ...collect($response->json('data'))->pluck('summary')->all()];
            $page++;
        } while ($page <= $response->json('meta.pagination.lastPage'));

        return $summaries;
    }

    public function test_the_history_covers_the_invoice_and_its_documents(): void
    {
        $admin = $this->actingAsAdmin();
        $invoice = $this->issuedCreditInvoice();

        $payment = $this->postJson("/api/invoices/{$invoice['id']}/payments", ['amount' => 50000, 'method' => 'cash'])
            ->assertCreated()->json('data');
        $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Monto mal cargado'])->assertOk();

        $note = $this->creditNote($invoice);
        $noteUrl = "/api/invoices/{$invoice['id']}/credit-notes/{$note['id']}";
        $document = $this->post("{$noteUrl}/documents", ['file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
        $this->get("{$noteUrl}/documents/{$document['id']}/download")->assertOk();
        $this->postJson("{$noteUrl}/verify")->assertOk();

        $this->postJson("/api/invoices/{$invoice['id']}/withholdings", [
            'tax' => 'vat',
            'amount' => 10000,
            'certificate_number' => '001-001-0000077',
            'certificate_stamp_number' => '17654321',
            'withholding_date' => now()->toDateString(),
        ])->assertCreated();

        // Otra factura con su pago: no se cuela en el historial de la primera.
        $other = $this->issuedCreditInvoice();
        $this->postJson("/api/invoices/{$other['id']}/payments", ['amount' => 77777, 'method' => 'transfer', 'reference' => 'TRF-1'])
            ->assertCreated();

        $summaries = $this->summaries($invoice);

        foreach ([
            'Factura creada como borrador',
            "Factura emitida con el número {$invoice['number']}",
            'Línea agregada: Tornillos',
            'Pago registrado: Gs. 50.000 en efectivo',
            'Pago anulado: Monto mal cargado',
            "Nota de crédito {$note['number']} registrada por Gs. 1.000",
            "Línea acreditada en la nota {$note['number']}: Tornillos por Gs. 1.000",
            "Adjunto nota.pdf subido a la nota {$note['number']}",
            'Adjunto nota.pdf descargado',
            "Nota de crédito {$note['number']} verificada",
            'Retención de IVA registrada por Gs. 10.000, comprobante 001-001-0000077',
        ] as $expected) {
            $this->assertNotEmpty(array_filter($summaries, fn (string $summary) => str_starts_with($summary, $expected)), "Falta: {$expected}");
        }

        // Factura a crédito: el pago lleva su recibo.
        $this->assertContains("Pago registrado: Gs. 50.000 en efectivo, recibo {$payment['receipt_number']}", $summaries);

        $this->assertEmpty(array_filter($summaries, fn (string $summary) => str_contains($summary, '77.777')));

        // El registro trae quién y cuándo, sin IP, navegador ni la ruta interna del archivo.
        $response = $this->history($invoice)->assertOk();
        $entry = $response->json('data.0');
        $this->assertSame(['id', 'event', 'subject', 'summary', 'changes', 'user', 'created_at'], array_keys($entry));
        $this->assertSame($admin->id, $entry['user']['id']);
        $raw = $response->getContent();
        $this->assertStringNotContainsString('ip_address', $raw);
        $this->assertStringNotContainsString('user_agent', $raw);
        $this->assertStringNotContainsString('credit-notes/', $raw);
        $this->assertStringNotContainsString('127.0.0.1', $raw);
    }

    public function test_changes_are_shown_with_spanish_labels_and_values(): void
    {
        $this->actingAsAdmin();
        $invoice = $this->issuedCreditInvoice();

        $issue = collect($this->history($invoice)->assertOk()->json('data'))
            ->firstWhere('summary', "Factura emitida con el número {$invoice['number']}");

        $this->assertSame('invoice', $issue['subject']['type']);
        $this->assertSame("Factura {$invoice['number']}", $issue['subject']['label']);
        $this->assertSame('updated', $issue['event']['value']);

        $changes = collect($issue['changes'])->keyBy('field');
        $this->assertSame(['field' => 'status', 'label' => 'Estado', 'old' => 'Borrador', 'new' => 'Emitida'], $changes['status']);
        $this->assertSame('Número', $changes['number']['label']);
        $this->assertNull($changes['number']['old']);
        $this->assertSame($invoice['number'], $changes['number']['new']);

        // Los campos internos no se muestran.
        foreach (['issuer_snapshot', 'issued_by', 'invoice_stamp_id', 'updated_at'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $changes->all());
        }

        // La condición se traduce y el vencimiento sale con formato de fecha.
        $condition = collect($this->history($invoice)->json('data'))
            ->first(fn (array $entry) => collect($entry['changes'])->contains('field', 'condition'));
        $change = collect($condition['changes'])->keyBy('field');
        $this->assertSame(['Contado', 'Crédito'], [$change['condition']['old'], $change['condition']['new']]);
        $this->assertSame(now()->addDays(30)->format('d/m/Y'), $change['due_date']['new']);
    }

    public function test_the_history_is_paginated_newest_first(): void
    {
        $this->actingAsAdmin();
        $invoice = $this->issuedCreditInvoice();
        $note = $this->creditNote($invoice);
        $noteUrl = "/api/invoices/{$invoice['id']}/credit-notes/{$note['id']}";
        $document = $this->post("{$noteUrl}/documents", ['file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');

        for ($i = 0; $i < 25; $i++) {
            $this->get("{$noteUrl}/documents/{$document['id']}/download")->assertOk();
        }

        $first = $this->history($invoice)->assertOk()
            ->assertJsonPath('meta.pagination.perPage', 25)
            ->assertJsonPath('meta.pagination.currentPage', 1)
            ->assertJsonCount(25, 'data');
        $total = $first->json('meta.pagination.total');
        $this->assertGreaterThan(25, $total);
        $this->assertSame((int) ceil($total / 25), $first->json('meta.pagination.lastPage'));

        $ids = collect($first->json('data'))->pluck('id');
        $this->assertSame($ids->sortDesc()->values()->all(), $ids->all());
        $this->assertSame('Adjunto nota.pdf descargado', $first->json('data.0.summary'));

        $second = $this->history($invoice, 2)->assertOk()->assertJsonPath('meta.pagination.currentPage', 2);
        $this->assertLessThan($ids->last(), $second->json('data.0.id'));
        $this->assertSame('Factura creada como borrador', collect($this->history($invoice, $first->json('meta.pagination.lastPage'))->json('data'))->last()['summary']);

        $this->history($invoice, 0)->assertUnprocessable()->assertJsonValidationErrors('page');
        $this->getJson("/api/invoices/{$invoice['id']}/history?page=abc")->assertUnprocessable();
    }

    public function test_cancellation_requests_and_their_decision_are_in_the_history(): void
    {
        $requester = $this->actingAsAdmin();
        $approver = $this->actingAsAdmin();
        Sanctum::actingAs($requester);
        $this->patchJson('/api/operation-policies/payment_cancel', ['mode' => 'second_user'])->assertOk();

        $invoice = $this->issuedCreditInvoice();
        $payment = $this->postJson("/api/invoices/{$invoice['id']}/payments", ['amount' => 50000, 'method' => 'card', 'reference' => 'POS-1'])
            ->assertCreated()->json('data');
        $approvalId = $this->postJson("/api/payments/{$payment['id']}/cancel", ['reason' => 'Cobro duplicado'])
            ->assertStatus(202)->json('data.id');

        Sanctum::actingAs($approver);
        $this->postJson("/api/operation-approvals/{$approvalId}/approve")->assertOk();

        $entries = collect($this->history($invoice)->assertOk()->json('data'));
        $request = $entries->first(fn (array $entry) => str_starts_with($entry['summary'], 'Autorización solicitada para anular el pago'));
        $this->assertNotNull($request);
        $this->assertStringEndsWith(': Cobro duplicado', $request['summary']);
        $this->assertSame('operation_approval', $request['subject']['type']);
        $this->assertSame($requester->id, $request['user']['id']);

        $decision = $entries->firstWhere('summary', 'Solicitud de autorización aprobada');
        $this->assertSame($approver->id, $decision['user']['id']);
        $this->assertNotNull($entries->firstWhere('summary', 'Pago anulado: Cobro duplicado'));
    }

    public function test_permissions_by_role(): void
    {
        $this->actingAsAdmin();
        $invoice = $this->issuedCreditInvoice();

        $this->actingAsRole('cajero');
        $this->history($invoice)->assertOk();

        // La recepción ve la factura pero no su historial.
        $this->actingAsRole('recepcionista');
        $this->getJson("/api/invoices/{$invoice['id']}")->assertOk();
        $this->history($invoice)->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');

        foreach (['jefe-taller', 'deposito'] as $role) {
            $this->actingAsRole($role);
            $this->history($invoice)->assertForbidden();
        }

        $this->actingAsMechanic();
        $this->history($invoice)->assertForbidden();

        $this->actingAsAdmin();
        $this->getJson('/api/invoices/999999/history')->assertNotFound()->assertJsonPath('error_code', 'RESOURCE_NOT_FOUND');
    }

    /**
     * La migración da el permiso al administrador y al cajero de un taller ya creado, se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000087_add_invoice_history_permission.php');
        $role = fn (string $name) => Role::findByName($name, 'api')->fresh()->permissions->pluck('name');

        $migration->down();
        $this->assertFalse(Permission::where('name', 'invoices.history')->exists());

        $migration->up();
        $migration->up();

        $this->assertTrue($role('administrador')->contains('invoices.history'));
        $this->assertTrue($role('cajero')->contains('invoices.history'));
        $this->assertFalse($role('recepcionista')->contains('invoices.history'));
        $this->assertSame(1, Permission::where('name', 'invoices.history')->count());
    }
}
