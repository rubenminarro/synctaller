<?php

namespace Tests\Feature\Clients;

use App\Enums\ClientKind;
use App\Models\Client;
use App\Support\Ruc;
use Illuminate\Support\Str;
use Tests\Feature\Parts\PartsTestCase;

/**
 * Dígito verificador del RUC (V10, reglas 6.1): un documento con forma de RUC
 * (dígitos, guion y un dígito) exige el dígito correcto en el alta, también en la
 * del cliente de una aseguradora, y en la edición solo si el documento cambia.
 */
class ClientRucTest extends PartsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
    }

    private function companyPayload(string $document): array
    {
        return [
            'kind' => 'company',
            'document_number' => $document,
            'business_name' => 'Transportes del Este S.A.',
            'email' => Str::lower(Str::random(8)).'@example.com',
            'phone' => '+595211'.random_int(100000, 999999),
        ];
    }

    private function personPayload(string $document): array
    {
        return [
            'document_number' => $document,
            'first_name' => 'Ana',
            'last_name' => 'Gomez',
            'email' => Str::lower(Str::random(8)).'@example.com',
            'phone' => '+595981'.random_int(100000, 999999),
        ];
    }

    public function test_check_digit_follows_the_set_module_11(): void
    {
        $this->assertSame(0, Ruc::checkDigit('80012345'));
        $this->assertSame(5, Ruc::checkDigit('80045678'));
        $this->assertSame(9, Ruc::checkDigit('1234567'));
        $this->assertSame('80023456-1', Ruc::withCheckDigit('80023456'));

        $this->assertTrue(Ruc::isValid('80012345-0'));
        $this->assertFalse(Ruc::isValid('80012345-6'));
        // Sin forma de RUC no hay dígito que comprobar.
        $this->assertTrue(Ruc::isValid('1234567'));
        $this->assertTrue(Ruc::isValid('QA-2001'));
        $this->assertTrue(Ruc::isValid('8001-23'));
    }

    public function test_store_accepts_a_valid_ruc_and_rejects_a_wrong_check_digit(): void
    {
        $this->postJson('/api/clients', $this->companyPayload('80012345-6'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['document_number' => 'El dígito verificador del RUC no es correcto.']);

        $this->assertDatabaseMissing('clients', ['document_number' => '80012345-6']);

        $this->postJson('/api/clients', $this->companyPayload('80012345-0'))->assertCreated();
    }

    public function test_a_person_with_ruc_is_validated_and_documents_without_ruc_shape_are_not(): void
    {
        $this->postJson('/api/clients', $this->personPayload('1234567-8'))
            ->assertStatus(422)->assertJsonValidationErrors('document_number');

        $this->postJson('/api/clients', $this->personPayload('1234567-9'))->assertCreated();
        $this->postJson('/api/clients', $this->personPayload('7654321'))->assertCreated();
        $this->postJson('/api/clients', $this->personPayload('QA-2001'))->assertCreated();
    }

    public function test_insurer_with_a_new_client_validates_the_check_digit(): void
    {
        $client = $this->companyPayload('80098765-4');
        unset($client['kind']);

        $this->postJson('/api/insurers', ['client' => $client])
            ->assertStatus(422)->assertJsonValidationErrors('client.document_number');

        $client['document_number'] = '80098765-9';

        $this->postJson('/api/insurers', ['client' => $client])->assertCreated();
    }

    public function test_update_validates_the_check_digit_only_when_the_document_changes(): void
    {
        // Cliente cargado antes de la regla, con un dígito incorrecto.
        $legacy = Client::create([
            'kind' => ClientKind::COMPANY,
            'document_number' => '80045678-1',
            'business_name' => 'Transportes del Este S.A.',
            'email' => 'legado@example.com',
            'phone' => '595216001234',
        ]);

        // El formulario manda el documento sin cambios: se sigue pudiendo editar.
        $this->patchJson("/api/clients/{$legacy->id}", [
            'document_number' => '80045678-1',
            'business_name' => 'Transportes del Este S.R.L.',
        ])->assertOk()->assertJsonPath('data.business_name', 'Transportes del Este S.R.L.');

        $this->patchJson("/api/clients/{$legacy->id}", ['document_number' => '80045678-2'])
            ->assertStatus(422)->assertJsonValidationErrors('document_number');

        $this->patchJson("/api/clients/{$legacy->id}", ['document_number' => '80045678-5'])
            ->assertOk()->assertJsonPath('data.document_number', '80045678-5');
    }
}
