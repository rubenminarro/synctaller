<?php

namespace Tests\Feature\Http;

use App\Models\ReceptionPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Receptions\ReceptionTestCase;

/**
 * Un texto que no es UTF-8 se rechaza con 422 VALIDATION_ERROR antes de guardarse, en toda la API (deuda #27,
 * RejectInvalidUtf8). Usa las fotos de recepción, donde se encontró el problema, con los helpers de ReceptionTestCase.
 * Se envía como formulario: postJson no puede codificar bytes inválidos.
 */
class InvalidUtf8Test extends ReceptionTestCase
{
    /** "vehículo" en Latin-1: la í es el byte 0xED. */
    private const LATIN1 = "veh\xEDculo";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('tenant_private');
    }

    public function test_photo_upload_with_a_latin1_description_is_rejected_and_saves_nothing(): void
    {
        $this->actingAsAdmin();
        $reception = $this->createReception();

        $this->post("/api/receptions/{$reception['id']}/photos", ['photos' => [
            ['file' => UploadedFile::fake()->image('frente.jpg'), 'description' => self::LATIN1],
        ]])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonPath('errors', ['photos.0.description' => ['El campo contiene caracteres no válidos.']]);

        $this->assertSame(0, ReceptionPhoto::count());
        $this->assertSame([], Storage::disk('tenant_private')->allFiles());
        $this->getJson("/api/receptions/{$reception['id']}/photos")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_photo_description_update_with_latin1_is_rejected_and_keeps_the_previous_value(): void
    {
        $this->actingAsAdmin();
        $reception = $this->createReception();
        $url = "/api/receptions/{$reception['id']}/photos";

        $photo = $this->post($url, ['photos' => [
            ['file' => UploadedFile::fake()->image('frente.jpg'), 'description' => 'Frente del vehículo'],
        ]])->assertCreated()->assertJsonPath('data.0.description', 'Frente del vehículo')->json('data.0');

        $this->patch("{$url}/{$photo['id']}", ['description' => self::LATIN1])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['description']);

        $this->getJson($url)->assertOk()->assertJsonPath('data.0.description', 'Frente del vehículo');
    }

    public function test_json_body_with_latin1_is_not_decoded_and_saves_nothing(): void
    {
        $this->actingAsAdmin();
        $reception = $this->createReception();
        $url = "/api/receptions/{$reception['id']}/photos";

        $photo = $this->post($url, ['photos' => [
            ['file' => UploadedFile::fake()->image('frente.jpg'), 'description' => 'Frente'],
        ]])->assertCreated()->json('data.0');

        $response = $this->call('PATCH', "{$url}/{$photo['id']}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '{"description":"'.self::LATIN1.'"}');

        $this->assertNotSame(500, $response->getStatusCode());
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.description', 'Frente');
    }

    public function test_query_string_with_latin1_is_rejected(): void
    {
        $this->actingAsAdmin();

        $this->get('/api/receptions?search='.rawurlencode(self::LATIN1))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['search']);
    }

    public function test_invalid_key_is_reported_with_its_bytes_replaced(): void
    {
        $this->actingAsAdmin();
        $reception = $this->createReception();

        // La respuesta sigue siendo JSON válido aunque la clave no sea UTF-8.
        $this->patch("/api/receptions/{$reception['id']}", [self::LATIN1 => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors(['veh?culo']);
    }

    public function test_unauthenticated_request_with_latin1_still_returns_401(): void
    {
        $this->get('/api/receptions?search='.rawurlencode(self::LATIN1))
            ->assertStatus(401)
            ->assertJsonPath('error_code', 'UNAUTHENTICATED');
    }

    public function test_public_route_with_latin1_is_rejected(): void
    {
        $this->post('/api/login', ['email' => 'admin@example.com', 'password' => self::LATIN1])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }
}
