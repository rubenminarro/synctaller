<?php

namespace Tests\Feature\Uploads;

use App\Exceptions\AppException;
use App\Models\AuditLog;
use App\Models\ClaimDocument;
use App\Models\User;
use App\Services\SecureFileStorage;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Servicio común de almacenamiento seguro (FAC-04, historial 2.161), sin depender de un módulo: nombre interno con la
 * extensión del contenido, datos del archivo guardado, transacción sin archivos huérfanos, descarga auditada y nombre
 * de descarga saneado. Los documentos de siniestros lo prueban además de punta a punta (ClaimDocumentTest).
 */
class SecureFileStorageTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('tenant_private');
    }

    private function storage(): SecureFileStorage
    {
        return app(SecureFileStorage::class);
    }

    private function user(): User
    {
        return User::create([
            'name' => 'usuario_'.Str::random(6),
            'first_name' => 'Ana',
            'last_name' => 'Prueba',
            'email' => Str::random(10).'@test.local',
            'password' => bcrypt('Secreta.Larga.2026'),
        ]);
    }

    /**
     * Archivo subido real: el tipo MIME sale del contenido, no del nombre.
     */
    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'securefile');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * Guarda el archivo y devuelve los datos que recibe el módulo (en un registro sin guardar).
     *
     * @return array<string, mixed>
     */
    private function storeFile(UploadedFile $file, string $directory): array
    {
        return $this->storage()->store($file, $directory, fn (Closure $write) => (new ClaimDocument)->forceFill($write()))->getAttributes();
    }

    public function test_the_file_is_stored_with_an_internal_name_and_its_data(): void
    {
        $data = $this->storeFile($this->file('Nota "de" crédito.PDF', self::PDF), '/credit-notes/7/');

        $this->assertMatchesRegularExpression('#^credit-notes/7/[0-9a-f-]{36}\.pdf$#', $data['path']);
        $this->assertSame('Nota "de" crédito.PDF', $data['original_name']);
        $this->assertSame('application/pdf', $data['mime']);
        $this->assertSame(strlen(self::PDF), $data['size']);
        $this->assertSame(hash('sha256', self::PDF), $data['sha256']);
        $this->assertSame(self::PDF, Storage::disk('tenant_private')->get($data['path']));
    }

    public function test_the_extension_comes_from_the_content_not_from_the_name(): void
    {
        $data = $this->storeFile($this->file('documento.txt', self::PDF), 'docs');

        $this->assertStringEndsWith('.pdf', $data['path']);
    }

    public function test_a_failure_after_writing_removes_the_file_and_rolls_back_the_record(): void
    {
        $users = User::count();

        try {
            $this->storage()->store($this->file('nota.pdf', self::PDF), 'docs', function (Closure $write) {
                $write();
                $this->user();

                throw new RuntimeException('Falla del módulo.');
            });
            $this->fail('Se esperaba la excepción del módulo.');
        } catch (RuntimeException $e) {
            $this->assertSame('Falla del módulo.', $e->getMessage());
        }

        $this->assertSame([], Storage::disk('tenant_private')->allFiles());
        $this->assertSame($users, User::count());
    }

    public function test_a_failure_before_writing_leaves_nothing(): void
    {
        $this->expectException(RuntimeException::class);

        try {
            $this->storage()->store($this->file('nota.pdf', self::PDF), 'docs', function () {
                throw new RuntimeException('El módulo rechaza el documento.');
            });
        } finally {
            $this->assertSame([], Storage::disk('tenant_private')->allFiles());
        }
    }

    public function test_the_download_is_audited_and_returns_the_safe_name(): void
    {
        $user = $this->user();
        Storage::disk('tenant_private')->put('docs/a.pdf', self::PDF);
        $document = (new ClaimDocument)->forceFill([
            'id' => 7,
            'path' => 'docs/a.pdf',
            'original_name' => "nota \"final\"/\x07.pdf",
            'mime' => 'application/pdf',
        ]);

        $file = $this->storage()->download($document, $user, new AppException('No está.', 404, 'X_MISSING'), ['claim_id' => 3]);

        $this->assertSame(['filename' => 'nota final.pdf', 'content' => self::PDF, 'mime' => 'application/pdf'], $file);

        $log = AuditLog::where('event', 'downloaded')->sole();
        $this->assertSame('claim_document', $log->auditable_type);
        $this->assertSame(7, $log->auditable_id);
        $this->assertSame(['claim_id' => 3], $log->new_values);
        $this->assertSame($user->id, $log->user_id);
    }

    public function test_a_missing_file_throws_the_module_exception_without_auditing(): void
    {
        $user = $this->user();
        $document = (new ClaimDocument)->forceFill(['id' => 7, 'path' => 'docs/no.pdf', 'original_name' => 'no.pdf', 'mime' => 'application/pdf']);
        $missing = new AppException('No está.', 404, 'X_MISSING');

        try {
            $this->storage()->download($document, $user, $missing, []);
            $this->fail('Se esperaba la excepción del módulo.');
        } catch (AppException $e) {
            $this->assertSame($missing, $e);
        }

        $this->assertSame(0, AuditLog::where('event', 'downloaded')->count());
    }

    public function test_the_download_name_has_no_quotes_slashes_or_control_characters(): void
    {
        $this->assertSame('a b.pdf', SecureFileStorage::safeFileName("a\" b\\/\r\n.pdf"));
        $this->assertSame('documento', SecureFileStorage::safeFileName(" \"/\x00 "));
    }
}
