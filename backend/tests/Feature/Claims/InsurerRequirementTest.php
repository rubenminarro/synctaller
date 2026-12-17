<?php

namespace Tests\Feature\Claims;

use App\Enums\ClaimStatus;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\ClaimDocument;
use App\Models\InsurerRequirement;
use App\Models\Reception;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * SIN-03: requisitos de las aseguradoras y su lista de control en el siniestro (docs/diseno-sin-03.md, reglas 12 a 17).
 * Solo informativos: nunca bloquean (D-11).
 */
class InsurerRequirementTest extends ClaimTestCase
{
    private function claimOn(Reception $reception, ?int $insurerId = null): Claim
    {
        return Claim::findOrFail($this->postJson('/api/claims', $this->claimBody($reception->id, $insurerId ?? $this->insurer()))->assertCreated()->json('data.id'));
    }

    private function requirement(int $insurerId, array $data): TestResponse
    {
        return $this->postJson("/api/insurers/{$insurerId}/requirements", $data);
    }

    private function mark(Claim $claim, int $requirementId, array $data): TestResponse
    {
        return $this->putJson("/api/claims/{$claim->id}/requirements/{$requirementId}", $data);
    }

    private function document(Claim $claim): ClaimDocument
    {
        return ClaimDocument::create([
            'claim_id' => $claim->id,
            'type' => 'loss_report',
            'original_name' => 'denuncia.pdf',
            'path' => 'claims/denuncia-'.self::uniqueDigits(6).'.pdf',
            'mime' => 'application/pdf',
            'size' => 1024,
            'sha256' => str_repeat('b', 64),
            'uploaded_by' => User::firstOrFail()->id,
        ]);
    }

    public function test_requirements_are_managed_in_the_insurer(): void
    {
        $this->actingAsAdmin();
        $insurerId = $this->insurer();

        $this->requirement($insurerId, [])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->requirement($insurerId, ['name' => 'Denuncia', 'stage' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('stage');
        $this->requirement($insurerId, ['name' => 'Denuncia', 'stage' => 'todo'])->assertUnprocessable()->assertJsonValidationErrors('stage');

        $first = $this->requirement($insurerId, ['name' => 'Denuncia policial', 'stage' => 'inspection'])->assertCreated()->json('data');
        $this->assertSame(1, $first['sort_order']);
        $this->assertTrue($first['is_active']);
        $this->assertFalse($first['in_use']);
        $second = $this->requirement($insurerId, ['name' => 'Fotos antes de desarmar', 'description' => 'Al menos cuatro.'])->assertCreated()->json('data');
        $this->assertSame(2, $second['sort_order']);
        $this->assertNull($second['stage']);

        // Nombre repetido en la misma aseguradora, sin distinguir mayúsculas; en otra aseguradora se admite.
        $this->requirement($insurerId, ['name' => 'denuncia policial'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->patchJson("/api/insurers/{$insurerId}/requirements/{$second['id']}", ['name' => 'DENUNCIA POLICIAL'])->assertUnprocessable();
        $other = $this->insurer();
        $this->requirement($other, ['name' => 'Denuncia policial'])->assertCreated();

        $this->patchJson("/api/insurers/{$insurerId}/requirements/{$second['id']}", ['stage' => 'repair', 'sort_order' => 0])->assertOk()
            ->assertJsonPath('data.stage.value', 'repair')->assertJsonPath('data.sort_order', 0);
        $this->assertSame([$second['id'], $first['id']], array_column($this->getJson("/api/insurers/{$insurerId}/requirements")->assertOk()->json('data'), 'id'));

        // De otra aseguradora: 404 (rutas anidadas).
        $this->patchJson("/api/insurers/{$other}/requirements/{$first['id']}", ['name' => 'X'])->assertNotFound();

        $this->deleteJson("/api/insurers/{$insurerId}/requirements/{$second['id']}")->assertOk();
        $this->assertNull(InsurerRequirement::find($second['id']));
        $this->assertTrue(AuditLog::where('auditable_type', 'insurer_requirement')->where('auditable_id', $first['id'])->exists());
    }

    public function test_the_claim_checklist_marks_requirements_without_blocking_anything(): void
    {
        $this->actingAsAdmin();
        $insurerId = $this->insurer();
        $claim = $this->claimOn($this->openReception(), $insurerId);
        $police = $this->requirement($insurerId, ['name' => 'Denuncia policial', 'stage' => 'inspection'])->assertCreated()->json('data.id');
        $photos = $this->requirement($insurerId, ['name' => 'Fotos', 'stage' => 'repair'])->assertCreated()->json('data.id');
        $invoice = $this->requirement($insurerId, ['name' => 'Factura con número de siniestro', 'stage' => 'billing'])->assertCreated()->json('data.id');
        $noStage = $this->requirement($insurerId, ['name' => 'Copia de la cédula'])->assertCreated()->json('data.id');

        // Los de la etapa abierta primero; después por etapa y sin etapa al final.
        $this->postJson("/api/claims/{$claim->id}/stages", ['stage' => 'repair'])->assertCreated();
        $data = $this->getJson("/api/claims/{$claim->id}/requirements")->assertOk()->json('data');
        $this->assertSame([$photos, $police, $invoice, $noStage], array_column(array_column($data['requirements'], 'requirement'), 'id'));
        $this->assertSame(4, $data['pending_count']);
        $this->assertSame('pending', $data['requirements'][0]['status']['value']);
        $this->assertContains('Faltan 4 requisitos de la aseguradora.', $this->getJson("/api/claims/{$claim->id}/summary")->json('data.alerts'));

        $document = $this->document($claim);
        $foreign = $this->document($this->claimOn($this->openReception(), $insurerId));
        $this->mark($claim, $police, ['status' => 'done', 'claim_document_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('claim_document_id');
        $this->mark($claim, $police, ['status' => 'todo'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $row = $this->mark($claim, $police, ['status' => 'done', 'notes' => 'Entregada al perito.', 'claim_document_id' => $document->id])->assertOk()->json('data');
        $this->assertSame('done', $row['status']['value']);
        $this->assertSame($document->id, $row['document']['id']);
        $this->assertNotNull($row['checked_by']);
        $this->mark($claim, $noStage, ['status' => 'not_applicable'])->assertOk();
        $this->mark($claim, $photos, ['status' => 'done'])->assertOk();
        $this->mark($claim, $photos, ['status' => 'pending'])->assertOk()->assertJsonPath('data.status.value', 'pending');
        $this->assertSame(2, $this->getJson("/api/claims/{$claim->id}/requirements")->json('data.pending_count'));
        $this->assertTrue(AuditLog::where('auditable_type', 'claim_requirement_check')->where('event', 'deleted')->exists());

        // El documento que respalda una marca no se da de baja.
        $this->deleteJson("/api/claims/{$claim->id}/documents/{$document->id}", ['reason' => 'Error de carga.'])->assertStatus(409)->assertJsonPath('error_code', 'CLAIM_DOCUMENT_IN_USE');

        // Con marcas no se elimina: se desactiva. Desactivado, sigue donde se marcó y desaparece donde no.
        $this->deleteJson("/api/insurers/{$insurerId}/requirements/{$police}")->assertStatus(409)->assertJsonPath('error_code', 'INSURER_REQUIREMENT_IN_USE');
        $this->assertTrue($this->getJson("/api/insurers/{$insurerId}/requirements")->json('data.0.in_use'));
        $this->patchJson("/api/insurers/{$insurerId}/requirements/{$police}", ['is_active' => false])->assertOk();
        $this->patchJson("/api/insurers/{$insurerId}/requirements/{$invoice}", ['is_active' => false])->assertOk();
        $ids = array_column(array_column($this->getJson("/api/claims/{$claim->id}/requirements")->json('data.requirements'), 'requirement'), 'id');
        $this->assertContains($police, $ids);
        $this->assertNotContains($invoice, $ids);
        $this->mark($claim, $invoice, ['status' => 'done'])->assertNotFound();

        // De otra aseguradora: 404.
        $foreignRequirement = $this->requirement($this->insurer(), ['name' => 'Otro'])->assertCreated()->json('data.id');
        $this->mark($claim, $foreignRequirement, ['status' => 'done'])->assertNotFound();

        // Con el siniestro cerrado se marca; cancelado, no. Ningún requisito cambia el estado del siniestro.
        $claim->update(['status' => ClaimStatus::CLOSED]);
        $this->mark($claim, $photos, ['status' => 'done'])->assertOk();
        $this->assertSame(ClaimStatus::CLOSED, $claim->fresh()->status);
        $claim->update(['status' => ClaimStatus::CANCELLED]);
        $this->mark($claim, $photos, ['status' => 'pending'])->assertUnprocessable()->assertJsonPath('error_code', 'CLAIM_REQUIREMENT_CLAIM_CANCELLED');
    }

    public function test_pending_requirements_do_not_block_the_work_order(): void
    {
        $this->actingAsAdmin();
        $insurerId = $this->insurer();
        $reception = $this->openReception();
        $claim = $this->claimOn($reception, $insurerId);
        $this->requirement($insurerId, ['name' => 'Denuncia policial'])->assertCreated();

        $budgetId = $this->postJson('/api/budgets', ['reception_id' => $reception->id])->assertCreated()->json('data.id');
        $item = $this->postJson("/api/budgets/{$budgetId}/items", [
            'type' => 'labor', 'description' => 'Chapería', 'quantity' => 1, 'unit_price' => 500000, 'responsibility' => 'insurer',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/budgets/{$budgetId}/send")->assertOk();
        $this->postJson("/api/budgets/{$budgetId}/insurer-authorizations", [
            'amounts_include_tax' => false, 'decided_at' => now()->toDateString(), 'channel' => 'email',
            'items' => [['budget_item_id' => $item, 'decision' => 'authorized']],
        ])->assertCreated();
        $this->postJson("/api/budgets/{$budgetId}/approve")->assertOk();

        $this->createWorkOrder($budgetId);
        $this->assertSame(1, $this->getJson("/api/claims/{$claim->id}/requirements")->json('data.pending_count'));
        $this->assertContains('Falta 1 requisito de la aseguradora.', $this->getJson("/api/claims/{$claim->id}/summary")->json('data.alerts'));
    }

    public function test_permissions_by_role(): void
    {
        $this->actingAsAdmin();
        $insurerId = $this->insurer();
        $claim = $this->claimOn($this->openReception(), $insurerId);
        $id = $this->requirement($insurerId, ['name' => 'Denuncia policial'])->assertCreated()->json('data.id');

        $this->actingAsRole('recepcionista');
        $created = $this->requirement($insurerId, ['name' => 'Fotos'])->assertCreated()->json('data.id');
        $this->patchJson("/api/insurers/{$insurerId}/requirements/{$created}", ['description' => 'Cuatro.'])->assertOk();
        $this->deleteJson("/api/insurers/{$insurerId}/requirements/{$created}")->assertOk();
        $this->mark($claim, $id, ['status' => 'done'])->assertOk();

        $this->actingAsRole('jefe-taller');
        $this->getJson("/api/insurers/{$insurerId}/requirements")->assertOk();
        $this->requirement($insurerId, ['name' => 'Otro'])->assertForbidden();
        $this->mark($claim, $id, ['status' => 'not_applicable'])->assertOk();

        $this->actingAsRole('cajero');
        $this->getJson("/api/insurers/{$insurerId}/requirements")->assertOk();
        $this->getJson("/api/claims/{$claim->id}/requirements")->assertOk();
        $this->requirement($insurerId, ['name' => 'Otro'])->assertForbidden();
        $this->patchJson("/api/insurers/{$insurerId}/requirements/{$id}", ['name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/insurers/{$insurerId}/requirements/{$id}")->assertForbidden();
        $this->mark($claim, $id, ['status' => 'pending'])->assertForbidden();

        foreach (['mechanic', 'deposito'] as $role) {
            $this->actingAsRole($role);
            $this->getJson("/api/insurers/{$insurerId}/requirements")->assertForbidden();
            $this->getJson("/api/claims/{$claim->id}/requirements")->assertForbidden();
        }
    }
}
