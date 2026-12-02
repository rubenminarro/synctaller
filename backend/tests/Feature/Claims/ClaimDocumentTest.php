<?php

namespace Tests\Feature\Claims;

use App\Enums\ClaimStatus;
use App\Exceptions\AntivirusException;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\ClaimDocument;
use App\Support\Antivirus\VirusScanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Concerns\MakesImages;
use Throwable;

/**
 * Documentos privados de siniestros (M4, decisión E): validación del archivo,
 * almacenamiento con nombre interno y sha256, descarga auditada, baja lógica,
 * aislamiento por siniestro y permisos.
 */
class ClaimDocumentTest extends ClaimTestCase
{
    use MakesImages;

    /** PNG de 1×1 px. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tenant_private');
    }

    private function claim(): Claim
    {
        $this->actingAsAdmin();
        $id = $this->postJson('/api/claims', $this->claimBody($this->openReception()->id, $this->insurer()))->json('data.id');

        return Claim::findOrFail($id);
    }

    /**
     * Archivo subido real (no UploadedFile::fake(), que informa el tipo según la extensión del nombre): el tipo MIME
     * sale del contenido, como en producción.
     */
    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'claimdoc');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function pdf(string $name = 'denuncia.pdf'): UploadedFile
    {
        return $this->file($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << >>\n%%EOF\n");
    }

    private function png(string $name = 'foto.png'): UploadedFile
    {
        return $this->file($name, base64_decode(self::PNG));
    }

    private function upload(Claim $claim, UploadedFile $file, string $type = 'loss_report')
    {
        return $this->post("/api/claims/{$claim->id}/documents", ['file' => $file, 'type' => $type, 'notes' => 'Original.'], ['Accept' => 'application/json']);
    }

    public function test_a_document_is_stored_privately_with_an_internal_name(): void
    {
        $claim = $this->claim();
        $file = $this->pdf();

        $data = $this->upload($claim, $file)
            ->assertCreated()
            ->assertJsonPath('data.type.label', 'Denuncia')
            ->assertJsonPath('data.original_name', 'denuncia.pdf')
            ->assertJsonPath('data.mime', 'application/pdf')
            ->assertJsonPath('data.sha256', hash_file('sha256', $file->getRealPath()))
            ->assertJsonMissingPath('data.path')
            ->json('data');

        $document = ClaimDocument::findOrFail($data['id']);
        $this->assertMatchesRegularExpression("#^claims/{$claim->id}/[0-9a-f-]{36}\\.pdf$#", $document->path);
        Storage::disk('tenant_private')->assertExists($document->path);

        // La ruta interna no sale ni en la auditoría.
        $created = AuditLog::where('auditable_type', 'claim_document')->where('event', 'created')->sole();
        $this->assertArrayNotHasKey('path', $created->new_values ?? []);

        $this->upload($claim, $this->png(), 'photo')->assertCreated()->assertJsonPath('data.mime', 'image/png');
        $this->getJson("/api/claims/{$claim->id}/documents")->assertOk()->assertJsonCount(2, 'data')->assertJsonMissingPath('data.0.path');
    }

    public function test_the_contract_and_the_declarant_id_back_the_claim(): void
    {
        // V20: respaldan la modalidad el contrato y la póliza, y se presenta la cédula del declarante.
        $claim = $this->claim();

        $this->upload($claim, $this->pdf(), 'contract')
            ->assertCreated()
            ->assertJsonPath('data.type.value', 'contract')
            ->assertJsonPath('data.type.label', 'Contrato');
        $this->upload($claim, $this->png(), 'declarant_id')
            ->assertCreated()
            ->assertJsonPath('data.type.value', 'declarant_id')
            ->assertJsonPath('data.type.label', 'Cédula del declarante');
    }

    public function test_dangerous_or_mismatched_files_are_rejected(): void
    {
        $claim = $this->claim();

        $svg = $this->file('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $html = $this->file('denuncia.pdf', '<html><body><script>alert(1)</script></body></html>');

        foreach ([$svg, $html, $this->png('foto.pdf'), $this->pdf('denuncia.png')] as $file) {
            $this->upload($claim, $file)->assertStatus(422)->assertJsonValidationErrors('file');
        }

        $this->upload($claim, UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf'))
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->upload($claim, $this->pdf(), 'otro')->assertStatus(422)->assertJsonValidationErrors('type');

        $this->assertSame(0, ClaimDocument::count());
        $this->assertSame([], Storage::disk('tenant_private')->allFiles());
    }

    public function test_the_download_is_an_audited_attachment(): void
    {
        $claim = $this->claim();
        $id = $this->upload($claim, $this->pdf('denuncia "final".pdf'))->json('data.id');

        $response = $this->get("/api/claims/{$claim->id}/documents/{$id}/download")->assertOk();

        $this->assertStringStartsWith('%PDF-1.4', $response->getContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('attachment; filename="denuncia final.pdf"', $response->headers->get('Content-Disposition'));

        $log = AuditLog::where('event', 'downloaded')->sole();
        $this->assertSame('claim_document', $log->auditable_type);
        $this->assertSame($id, $log->auditable_id);
        $this->assertSame($claim->id, $log->new_values['claim_id']);
    }

    public function test_a_deleted_document_is_no_longer_available_but_the_file_is_kept(): void
    {
        $claim = $this->claim();
        $id = $this->upload($claim, $this->pdf())->json('data.id');
        $path = ClaimDocument::findOrFail($id)->path;

        $this->actingAsRole('recepcionista');
        $this->deleteJson("/api/claims/{$claim->id}/documents/{$id}", ['reason' => 'Duplicado.'])->assertForbidden();

        $this->actingAsAdmin();
        $this->deleteJson("/api/claims/{$claim->id}/documents/{$id}", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->deleteJson("/api/claims/{$claim->id}/documents/{$id}", ['reason' => 'Duplicado.'])->assertOk();

        $this->get("/api/claims/{$claim->id}/documents/{$id}/download", ['Accept' => 'application/json'])->assertNotFound();
        $this->getJson("/api/claims/{$claim->id}/documents")->assertOk()->assertJsonCount(0, 'data');
        Storage::disk('tenant_private')->assertExists($path);
        $this->assertSame('Duplicado.', ClaimDocument::withTrashed()->findOrFail($id)->deletion_reason);
    }

    public function test_documents_belong_to_their_claim_and_follow_its_status(): void
    {
        $claim = $this->claim();
        $id = $this->upload($claim, $this->pdf())->json('data.id');
        $other = $this->claim();

        $this->get("/api/claims/{$other->id}/documents/{$id}/download", ['Accept' => 'application/json'])->assertNotFound();

        // Cerrado (entregado): se siguen aceptando documentos. Cancelado: no.
        $other->update(['status' => ClaimStatus::CLOSED]);
        $this->upload($other, $this->pdf(), 'adjuster_report')->assertCreated();

        $this->postJson("/api/claims/{$claim->id}/cancel", ['reason' => 'Error de carga.'])->assertOk();
        $this->upload($claim, $this->pdf())->assertStatus(422)->assertJsonPath('error_code', 'CLAIM_NOT_EDITABLE');
    }

    public function test_permissions_by_role(): void
    {
        $claim = $this->claim();
        $id = $this->upload($claim, $this->pdf())->json('data.id');

        $this->actingAsRole('jefe-taller');
        $this->upload($claim, $this->png(), 'photo')->assertCreated();

        $this->actingAsRole('cajero');
        $this->getJson("/api/claims/{$claim->id}/documents")->assertOk();
        $this->get("/api/claims/{$claim->id}/documents/{$id}/download")->assertOk();
        $this->upload($claim, $this->pdf())->assertForbidden();

        $this->actingAsMechanic();
        $this->getJson("/api/claims/{$claim->id}/documents")->assertForbidden();
        $this->get("/api/claims/{$claim->id}/documents/{$id}/download", ['Accept' => 'application/json'])->assertForbidden();

        $this->actingAsRole('deposito');
        $this->getJson("/api/claims/{$claim->id}/documents")->assertForbidden();
    }

    /**
     * C1 (historial 2.118): la imagen de un documento se guarda re-codificada y sin metadatos, con el tamaño y el
     * sha256 del archivo guardado (el que se descarga). El PDF se guarda tal cual.
     */
    public function test_an_image_document_is_recoded_and_its_hash_is_the_stored_one(): void
    {
        $claim = $this->claim();
        $original = $this->jpegWithExif('dano.jpg', 3000, 1500);

        $data = $this->upload($claim, $original, 'photo')->assertCreated()->assertJsonPath('data.mime', 'image/jpeg')->json('data');

        $document = ClaimDocument::findOrFail($data['id']);
        $stored = Storage::disk('tenant_private')->get($document->path);
        $this->assertStringNotContainsString(self::EXIF_SECRET, $stored);
        $this->assertSame([3000, 1500], array_slice(getimagesizefromstring($stored), 0, 2), 'Un documento no se achica.');
        $this->assertSame(hash('sha256', $stored), $data['sha256']);
        $this->assertSame(strlen($stored), $document->size);
        $this->assertNotSame(hash_file('sha256', $original->getRealPath()), $data['sha256']);

        $pdf = $this->pdf();
        $pdfData = $this->upload($claim, $pdf)->assertCreated()->json('data');
        $this->assertSame(hash_file('sha256', $pdf->getRealPath()), $pdfData['sha256']);

        $this->upload($claim, $this->corruptJpeg(), 'photo')
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'La imagen está dañada o incompleta y no se puede leer.');
    }

    /**
     * Antivirus de prueba (C2, historial 2.119): anota cada archivo que recibe y responde lo que se le indica.
     *
     * @param  string|Throwable|null  $result  firma detectada, excepción a lanzar o null (limpio)
     */
    private function fakeScanner(string|Throwable|null $result): VirusScanner
    {
        $scanner = new class($result) implements VirusScanner
        {
            /** @var list<string> */
            public array $scanned = [];

            public function __construct(private readonly string|Throwable|null $result) {}

            public function scan(string $path): ?string
            {
                $this->scanned[] = (string) file_get_contents($path);

                if ($this->result instanceof Throwable) {
                    throw $this->result;
                }

                return $this->result;
            }
        };

        $this->app->instance(VirusScanner::class, $scanner);

        return $scanner;
    }

    /**
     * C2 (historial 2.119; reglas 6.37): el PDF pasa por el antivirus antes de guardarse; el que el antivirus aprueba se
     * guarda tal cual.
     */
    public function test_a_pdf_is_scanned_before_it_is_stored(): void
    {
        $claim = $this->claim();
        $scanner = $this->fakeScanner(null);
        $pdf = $this->pdf();

        $this->upload($claim, $pdf)->assertCreated();

        $this->assertSame([file_get_contents($pdf->getRealPath())], $scanner->scanned);
        $this->assertSame(1, ClaimDocument::count());
    }

    public function test_an_infected_pdf_is_rejected_in_its_field_and_logged(): void
    {
        $claim = $this->claim();
        $this->fakeScanner('Win.Test.EICAR_HDB-1');
        Log::spy();

        $this->upload($claim, $this->pdf())
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonPath('errors.file.0', 'El archivo no se aceptó: el antivirus detectó contenido malicioso.');

        $this->assertSame(0, ClaimDocument::count());
        $this->assertSame([], Storage::disk('tenant_private')->allFiles());
        Log::shouldHaveReceived('warning')->with('Archivo rechazado por el antivirus.', Mockery::on(
            fn (array $context) => $context['signature'] === 'Win.Test.EICAR_HDB-1' && $context['original_name'] === 'denuncia.pdf'
                && $context['tenant_id'] !== null && $context['user_id'] !== null
        ))->once();
    }

    public function test_without_antivirus_the_upload_is_rejected(): void
    {
        $claim = $this->claim();
        $this->fakeScanner(AntivirusException::unavailable('Sin conexión con clamd (prueba).'));
        Log::spy();

        $this->upload($claim, $this->pdf())
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'ANTIVIRUS_UNAVAILABLE')
            ->assertJsonPath('message', 'No se pudo analizar el archivo. Intente de nuevo en unos minutos.');

        $this->assertSame(0, ClaimDocument::count());
        $this->assertSame([], Storage::disk('tenant_private')->allFiles());
        // Una sola línea, con el motivo, el taller y el usuario (sin el informe con la traza de Laravel).
        Log::shouldHaveReceived('error')->with('Antivirus no disponible: la subida se rechaza.', Mockery::on(
            fn (array $context) => $context['reason'] === 'Sin conexión con clamd (prueba).'
                && $context['tenant_id'] !== null && $context['user_id'] !== null
        ))->once();
        Log::shouldNotHaveReceived('error', fn (string $message) => $message !== 'Antivirus no disponible: la subida se rechaza.');
    }

    /**
     * Las imágenes no pasan por el antivirus (se re-codifican, 6.36), ni un archivo que ya falló otra validación.
     */
    public function test_images_and_invalid_files_are_not_scanned(): void
    {
        $claim = $this->claim();
        $scanner = $this->fakeScanner(AntivirusException::unavailable('No se tenía que llamar.'));

        $this->upload($claim, $this->png(), 'photo')->assertCreated();
        $this->upload($claim, $this->pdf('denuncia.png'))->assertStatus(422)->assertJsonValidationErrors('file');
        $this->upload($claim, $this->pdf(), 'otro')->assertStatus(422)->assertJsonValidationErrors('type');

        $this->assertSame([], $scanner->scanned);
    }
}
