<?php

namespace Tests\Feature\Invoices;

use App\Exceptions\InvoiceException;
use App\Models\AuditLog;
use App\Models\CreditNoteDocument;
use App\Models\InvoiceCreditNote;
use App\Models\InvoiceStamp;
use App\Support\Antivirus\VirusScanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Motivo tipificado, verificación y adjuntos de las notas de crédito (FAC-03, historial 2.165): validación del archivo,
 * almacenamiento con nombre interno, descarga auditada, baja lógica, bloqueos por estado y permisos.
 */
class CreditNoteDocumentTest extends InvoiceTestCase
{
    /** PNG de 1×1 px. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tenant_private');
    }

    /**
     * Nota registrada por el administrador sobre una factura emitida: [factura, nota].
     *
     * @return array{0: array, 1: array}
     */
    private function creditNote(): array
    {
        $this->actingAsAdmin();

        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoice = $this->postJson('/api/invoices/'.$this->readyInvoice()['id'].'/issue')->assertOk()->json('data');
        $note = $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [
            'number' => '001-001-'.random_int(1000000, 9999999),
            'stamp_number' => '12345678',
            'issue_date' => now()->toDateString(),
            'reason' => 'Descuento acordado.',
            'reason_code' => 'discount',
            'items' => [['invoice_item_id' => $this->item($invoice, 'Tornillos')['id'], 'amount' => 1000]],
        ])->assertCreated()->json('data');

        return [$invoice, $note];
    }

    private function url(array $note, string $suffix = ''): string
    {
        return "/api/invoices/{$note['invoice_id']}/credit-notes/{$note['id']}{$suffix}";
    }

    /**
     * Archivo subido real (no UploadedFile::fake(), que informa el tipo según la extensión del nombre).
     */
    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'cndoc');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function pdf(string $name = 'nota.pdf'): UploadedFile
    {
        return $this->file($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << >>\n%%EOF\n");
    }

    private function xml(string $name = 'nota.xml'): UploadedFile
    {
        return $this->file($name, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<rDE><dDTE>nota de crédito</dDTE></rDE>\n");
    }

    private function png(string $name = 'talonario.png'): UploadedFile
    {
        return $this->file($name, base64_decode(self::PNG));
    }

    private function upload(array $note, UploadedFile $file)
    {
        return $this->post($this->url($note, '/documents'), ['file' => $file, 'notes' => 'Original.'], ['Accept' => 'application/json']);
    }

    /**
     * Antivirus de prueba: devuelve la firma indicada (o null, limpio) y guarda lo que analizó.
     */
    private function fakeScanner(?string $signature): object
    {
        $scanner = new class($signature) implements VirusScanner
        {
            /** @var list<string> */
            public array $scanned = [];

            public function __construct(private readonly ?string $signature) {}

            public function scan(string $path): ?string
            {
                $this->scanned[] = (string) file_get_contents($path);

                return $this->signature;
            }
        };

        $this->app->instance(VirusScanner::class, $scanner);

        return $scanner;
    }

    public function test_the_reason_code_is_required_and_shown_with_its_label(): void
    {
        [$invoice, $note] = $this->creditNote();

        $this->assertSame(['value' => 'discount', 'label' => 'Descuento o bonificación'], $note['reason_code']);
        $this->assertNull($note['verified_at']);
        $this->assertSame([], $note['documents']);

        $body = [
            'number' => '001-001-0000001',
            'stamp_number' => '12345678',
            'issue_date' => now()->toDateString(),
            'reason' => 'Sin tipo.',
            'items' => [['invoice_item_id' => $this->item($invoice, 'Tornillos')['id'], 'amount' => 1000]],
        ];
        $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", $body)
            ->assertStatus(422)->assertJsonValidationErrors(['reason_code' => 'El tipo de motivo es obligatorio.']);
        $this->postJson("/api/invoices/{$invoice['id']}/credit-notes", [...$body, 'reason_code' => 'typo'])
            ->assertStatus(422)->assertJsonValidationErrors('reason_code');

        // Una nota registrada antes de FAC-03 queda sin tipo.
        InvoiceCreditNote::whereKey($note['id'])->toBase()->update(['reason_code' => null]);
        $this->getJson($this->url($note))->assertOk()->assertJsonPath('data.reason_code', null);
    }

    public function test_a_document_is_stored_privately_and_listed_in_the_note(): void
    {
        [$invoice, $note] = $this->creditNote();
        $this->actingAsRole('cajero');
        $file = $this->pdf();

        $data = $this->upload($note, $file)
            ->assertCreated()
            ->assertJsonPath('data.original_name', 'nota.pdf')
            ->assertJsonPath('data.mime', 'application/pdf')
            ->assertJsonPath('data.notes', 'Original.')
            ->assertJsonMissingPath('data.path')
            ->json('data');

        $document = CreditNoteDocument::findOrFail($data['id']);
        $this->assertMatchesRegularExpression("#^credit-notes/{$note['id']}/[0-9a-f-]{36}\\.pdf$#", $document->path);
        $this->assertSame(hash_file('sha256', $file->getRealPath()), $data['sha256']);
        Storage::disk('tenant_private')->assertExists($document->path);

        $this->getJson($this->url($note))->assertOk()
            ->assertJsonPath('data.documents.0.id', $data['id'])
            ->assertJsonPath('data.documents.0.uploaded_by.name', $document->uploader->name);
        $this->getJson("/api/invoices/{$invoice['id']}")->assertOk()
            ->assertJsonPath('data.credit_notes.0.documents.0.original_name', 'nota.pdf');

        $created = AuditLog::where('auditable_type', 'credit_note_document')->where('event', 'created')->sole();
        $this->assertArrayNotHasKey('path', $created->new_values);
    }

    public function test_xml_and_images_are_accepted(): void
    {
        [, $note] = $this->creditNote();

        $this->upload($note, $this->xml())->assertCreated()->assertJsonPath('data.mime', 'text/xml');
        $this->upload($note, $this->png())->assertCreated()->assertJsonPath('data.mime', 'image/png');

        $this->assertSame(['xml', 'png'], CreditNoteDocument::orderBy('id')->get()->map(fn ($d) => pathinfo($d->path, PATHINFO_EXTENSION))->all());
    }

    public function test_dangerous_or_mismatched_files_are_rejected(): void
    {
        [, $note] = $this->creditNote();

        $files = [
            $this->file('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            $this->file('nota.pdf', '<html><body><script>alert(1)</script></body></html>'),
            // Sin la declaración, el XML se detecta como texto plano.
            $this->file('nota.xml', '<rDE><dDTE>1</dDTE></rDE>'),
            $this->png('nota.pdf'),
            $this->pdf('nota.xml'),
            $this->xml('nota.pdf'),
        ];

        foreach ($files as $file) {
            $this->upload($note, $file)->assertStatus(422)->assertJsonValidationErrors('file');
        }

        $this->upload($note, UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf'))
            ->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertSame(0, CreditNoteDocument::count());
        $this->assertSame([], Storage::disk('tenant_private')->allFiles());
    }

    public function test_pdf_and_xml_go_through_the_antivirus_and_images_do_not(): void
    {
        [, $note] = $this->creditNote();
        $scanner = $this->fakeScanner(null);

        $pdf = $this->pdf();
        $xml = $this->xml();
        $this->upload($note, $pdf)->assertCreated();
        $this->upload($note, $xml)->assertCreated();
        $this->upload($note, $this->png())->assertCreated();

        $this->assertSame([file_get_contents($pdf->getRealPath()), file_get_contents($xml->getRealPath())], $scanner->scanned);

        $this->fakeScanner('Win.Test.EICAR_HDB-1');
        $this->upload($note, $this->xml())
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'El archivo no se aceptó: el antivirus detectó contenido malicioso.');
        $this->assertSame(3, CreditNoteDocument::count());
    }

    public function test_the_download_is_an_audited_attachment(): void
    {
        [, $note] = $this->creditNote();
        $id = $this->upload($note, $this->xml('nota "final".xml'))->json('data.id');

        $this->actingAsRole('cajero');
        $response = $this->get($this->url($note, "/documents/{$id}/download"))->assertOk();

        $this->assertStringStartsWith('<?xml', $response->getContent());
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('attachment; filename="nota final.xml"', $response->headers->get('Content-Disposition'));

        $log = AuditLog::where('event', 'downloaded')->sole();
        $this->assertSame('credit_note_document', $log->auditable_type);
        $this->assertSame($id, $log->auditable_id);
        $this->assertSame($note['id'], $log->new_values['invoice_credit_note_id']);

        Storage::disk('tenant_private')->delete(CreditNoteDocument::findOrFail($id)->path);
        $this->get($this->url($note, "/documents/{$id}/download"), ['Accept' => 'application/json'])
            ->assertNotFound()->assertJsonPath('error_code', 'CREDIT_NOTE_DOCUMENT_FILE_MISSING');
    }

    public function test_a_deleted_document_is_no_longer_available_but_the_file_is_kept(): void
    {
        [, $note] = $this->creditNote();
        $id = $this->upload($note, $this->pdf())->json('data.id');
        $path = CreditNoteDocument::findOrFail($id)->path;

        $this->actingAsRole('cajero');
        $this->deleteJson($this->url($note, "/documents/{$id}"), ['reason' => 'Duplicado.'])->assertForbidden();

        $this->actingAsAdmin();
        $this->deleteJson($this->url($note, "/documents/{$id}"), [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->deleteJson($this->url($note, "/documents/{$id}"), ['reason' => 'Duplicado.'])->assertOk();

        $this->get($this->url($note, "/documents/{$id}/download"), ['Accept' => 'application/json'])->assertNotFound();
        $this->getJson($this->url($note))->assertOk()->assertJsonCount(0, 'data.documents');
        Storage::disk('tenant_private')->assertExists($path);
        $deleted = CreditNoteDocument::withTrashed()->findOrFail($id);
        $this->assertSame('Duplicado.', $deleted->deletion_reason);
        $this->assertNotNull($deleted->deleted_by);
    }

    public function test_documents_belong_to_their_note(): void
    {
        [, $first] = $this->creditNote();
        [, $second] = $this->creditNote();
        $id = $this->upload($first, $this->pdf())->json('data.id');

        $this->get($this->url($second, "/documents/{$id}/download"), ['Accept' => 'application/json'])->assertNotFound();
        $this->deleteJson($this->url($second, "/documents/{$id}"), ['reason' => 'Ajeno.'])->assertNotFound();
        // La nota de otra factura tampoco.
        $this->post("/api/invoices/{$second['invoice_id']}/credit-notes/{$first['id']}/documents", ['file' => $this->pdf()], ['Accept' => 'application/json'])
            ->assertNotFound();
    }

    public function test_verification_needs_a_document_and_locks_the_documents(): void
    {
        [, $note] = $this->creditNote();

        $this->postJson($this->url($note, '/verify'))
            ->assertStatus(422)->assertJsonPath('error_code', 'CREDIT_NOTE_DOCUMENT_REQUIRED');

        // Un adjunto dado de baja no cuenta.
        $gone = $this->upload($note, $this->pdf())->json('data.id');
        $this->deleteJson($this->url($note, "/documents/{$gone}"), ['reason' => 'Equivocado.'])->assertOk();
        $this->postJson($this->url($note, '/verify'))
            ->assertStatus(422)->assertJsonPath('error_code', 'CREDIT_NOTE_DOCUMENT_REQUIRED');

        $id = $this->upload($note, $this->pdf())->json('data.id');
        $admin = auth()->user();
        $verified = $this->postJson($this->url($note, '/verify'))
            ->assertOk()
            ->assertJsonPath('data.verified_by.name', $admin->name)
            ->json('data');
        $this->assertNotNull($verified['verified_at']);

        $this->postJson($this->url($note, '/verify'))
            ->assertStatus(422)->assertJsonPath('error_code', 'CREDIT_NOTE_NOT_VERIFIABLE');
        $this->upload($note, $this->pdf())
            ->assertStatus(422)->assertJsonPath('error_code', 'CREDIT_NOTE_DOCUMENTS_LOCKED');
        $this->deleteJson($this->url($note, "/documents/{$id}"), ['reason' => 'Equivocado.'])
            ->assertStatus(422)->assertJsonPath('error_code', 'CREDIT_NOTE_DOCUMENTS_LOCKED');

        // La verificación no se cambia ni se quita.
        $this->assertThrows(
            fn () => InvoiceCreditNote::findOrFail($note['id'])->update(['verified_at' => null]),
            InvoiceException::class
        );

        // Una nota verificada se puede anular igual.
        $this->postJson($this->url($note, '/cancel'), ['reason' => 'Mal cargada.'])->assertOk()
            ->assertJsonPath('data.status.value', 'cancelled')
            ->assertJsonPath('data.verified_by.name', $admin->name);
    }

    public function test_a_cancelled_note_is_not_verified_and_its_documents_do_not_change(): void
    {
        [, $note] = $this->creditNote();
        $id = $this->upload($note, $this->pdf())->json('data.id');
        $this->postJson($this->url($note, '/cancel'), ['reason' => 'Mal cargada.'])->assertOk();

        $this->postJson($this->url($note, '/verify'))
            ->assertStatus(422)->assertJsonPath('error_code', 'CREDIT_NOTE_NOT_VERIFIABLE');
        $this->upload($note, $this->pdf())
            ->assertStatus(422)->assertJsonPath('error_code', 'CREDIT_NOTE_DOCUMENTS_LOCKED');
        $this->deleteJson($this->url($note, "/documents/{$id}"), ['reason' => 'Equivocado.'])
            ->assertStatus(422)->assertJsonPath('error_code', 'CREDIT_NOTE_DOCUMENTS_LOCKED');
        // Sus adjuntos se siguen bajando.
        $this->get($this->url($note, "/documents/{$id}/download"))->assertOk();
        $this->assertSame(1, CreditNoteDocument::count());
    }

    public function test_permissions_by_role(): void
    {
        [, $note] = $this->creditNote();
        $id = $this->upload($note, $this->pdf())->json('data.id');

        // La recepción ve la nota y sus adjuntos, pero no los baja ni los sube.
        $this->actingAsRole('recepcionista');
        $this->getJson($this->url($note))->assertOk()->assertJsonCount(1, 'data.documents');
        $this->get($this->url($note, "/documents/{$id}/download"), ['Accept' => 'application/json'])->assertForbidden();
        $this->upload($note, $this->pdf())->assertForbidden();
        $this->postJson($this->url($note, '/verify'))->assertForbidden();

        $this->actingAsMechanic();
        $this->get($this->url($note, "/documents/{$id}/download"), ['Accept' => 'application/json'])->assertForbidden();

        // El cajero sube y baja, pero no da de baja ni verifica.
        $this->actingAsRole('cajero');
        $this->upload($note, $this->pdf())->assertCreated();
        $this->get($this->url($note, "/documents/{$id}/download"))->assertOk();
        $this->deleteJson($this->url($note, "/documents/{$id}"), ['reason' => 'Duplicado.'])->assertForbidden();
        $this->postJson($this->url($note, '/verify'))->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');

        $this->actingAsAdmin();
        $this->postJson($this->url($note, '/verify'))->assertOk();
    }

    /**
     * Las migraciones se revierten y se vuelven a aplicar; la de permisos se los da a los roles de un taller ya creado,
     * según la matriz, y repetirla no duplica nada.
     */
    public function test_the_migrations_apply_to_existing_workshops(): void
    {
        $schema = require database_path('migrations/0001_01_01_000085_add_reason_verification_and_documents_to_credit_notes.php');
        $schema->down();
        $this->assertFalse(Schema::hasTable('credit_note_documents'));
        $this->assertFalse(Schema::hasColumn('invoice_credit_notes', 'verified_by'));
        $schema->up();
        $this->assertTrue(Schema::hasColumns('invoice_credit_notes', ['reason_code', 'verified_by', 'verified_at']));

        $permissions = require database_path('migrations/0001_01_01_000086_add_credit_note_verification_and_document_permissions.php');
        $role = fn (string $name) => Role::findByName($name, 'api')->fresh()->permissions->pluck('name');

        $permissions->down();
        $this->assertFalse(Permission::where('name', 'credit-note-documents.store')->exists());

        $permissions->up();
        $permissions->up();

        $this->assertTrue($role('administrador')->contains('invoice-credit-notes.verify'));
        $this->assertTrue($role('administrador')->contains('credit-note-documents.destroy'));
        $this->assertTrue($role('cajero')->contains('credit-note-documents.store'));
        $this->assertTrue($role('cajero')->contains('credit-note-documents.download'));
        $this->assertFalse($role('cajero')->contains('credit-note-documents.destroy'));
        $this->assertFalse($role('cajero')->contains('invoice-credit-notes.verify'));
        $this->assertFalse($role('recepcionista')->contains('credit-note-documents.download'));
        $this->assertSame(1, Permission::where('name', 'credit-note-documents.store')->count());
    }
}
