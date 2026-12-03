<?php

namespace App\Console\Commands;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Multitenancy\TenantStorage;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Phar;
use PharData;
use RuntimeException;
use Throwable;

/**
 * Respaldo diario (runbook de `docs/produccion.md`, "Backup"; V9a y V9b, historial 2.109 y 2.111; comando en 2.113). Sube al
 * disco de `config('backup.disk')` (R2 en producción), bajo una carpeta por corrida (`{fecha}-{hora}/`):
 *
 * - `central.sql.gz`: la base central (sin `--tenant`).
 * - `tenant-{id}/database.sql.gz`: la base de cada taller con base, es decir activos, suspendidos y dados de baja sin
 *   `database_deleted_at`. Un alta sin terminar (`provisioning`) no se respalda.
 * - `tenant-{id}/public.tar.gz` y `tenant-{id}/private.tar.gz`: sus dos carpetas de storage, si tienen archivos.
 *
 * Las bases se vuelcan con `mysqldump --single-transaction --routines --set-gtid-purged=OFF`, para que el usuario de la
 * aplicación las pueda importar al restaurar (el runbook de restauración las importa así). La
 * contraseña va en un archivo de opciones temporal con permisos 600 (`--defaults-extra-file`), nunca en la línea de
 * comandos, que verían los demás procesos. No activa ningún taller: vuelca la base por su nombre y lee sus carpetas por
 * su id.
 *
 * Si un taller falla, se registra en el log (`Falló el respaldo del taller.` con su `tenant_id`), los demás siguen y el
 * comando termina con código 1. La retención (30 días) la aplica el bucket: el comando no borra respaldos.
 */
class BackupTenants extends Command
{
    protected $signature = 'tenants:backup
        {--tenant=* : Id del taller (se puede repetir). Sin la opción, la central y todos los talleres con base}';

    protected $description = 'Respalda la base central, la base de cada taller y sus archivos en el disco de respaldos';

    private string $workDir;

    public function handle(Filesystem $files): int
    {
        $ids = array_map('intval', $this->option('tenant'));
        $tenants = $this->backupable()
            ->when($ids !== [], fn ($query) => $query->whereKey($ids))
            ->orderBy('id')
            ->get();

        $failed = false;

        foreach (array_diff($ids, $tenants->modelKeys()) as $id) {
            $this->error("Taller #{$id}: no existe o no tiene base para respaldar.");
            $failed = true;
        }

        $prefix = now()->format('Y-m-d-His');
        $this->workDir = storage_path('app/backup-tmp/'.Str::uuid());
        $files->ensureDirectoryExists($this->workDir, 0700);

        try {
            if ($ids === []) {
                $failed = ! $this->runStep('La base central', fn () => $this->backupDatabase(
                    (string) config('database.connections.central.database'),
                    "{$prefix}/central.sql.gz",
                )) || $failed;
            }

            foreach ($tenants as $tenant) {
                $failed = ! $this->runStep("Taller #{$tenant->id} ({$tenant->name})", function () use ($tenant, $prefix) {
                    $this->backupDatabase($tenant->database, "{$prefix}/tenant-{$tenant->id}/database.sql.gz");

                    $public = $this->backupDirectory($this->storageRoot('public', $tenant), "{$prefix}/tenant-{$tenant->id}/public.tar.gz");
                    $private = $this->backupDirectory($this->storageRoot('tenant_private', $tenant), "{$prefix}/tenant-{$tenant->id}/private.tar.gz");

                    return 'base'.($public ? ', archivos públicos' : '').($private ? ', archivos privados' : '');
                }, $tenant) || $failed;
            }
        } finally {
            $files->deleteDirectory($this->workDir);
        }

        if ($tenants->isEmpty() && $ids === []) {
            $this->info('No hay talleres con base para respaldar.');
        }

        $this->line($failed ? "Respaldo {$prefix} terminado con errores." : "Respaldo {$prefix} terminado.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Talleres con base: activos, suspendidos y dados de baja cuya base no se borró todavía (runbook, "Backup").
     *
     * @return Builder<Tenant>
     */
    private function backupable(): Builder
    {
        return Tenant::query()->where(fn ($query) => $query
            ->whereIn('status', [TenantStatus::ACTIVE, TenantStatus::SUSPENDED])
            ->orWhere(fn ($query) => $query->where('status', TenantStatus::CANCELLED)->whereNull('database_deleted_at')));
    }

    /**
     * @param  callable(): (string|null)  $step  devuelve el detalle de lo respaldado
     */
    private function runStep(string $label, callable $step, ?Tenant $tenant = null): bool
    {
        try {
            $detail = $step();
            $this->info($detail === null ? "{$label}: respaldada." : "{$label}: respaldado ({$detail}).");

            return true;
        } catch (Throwable $e) {
            Log::error($tenant === null ? 'Falló el respaldo de la base central.' : 'Falló el respaldo del taller.', array_filter([
                'tenant_id' => $tenant?->id,
                'exception' => $e->getMessage(),
            ]));
            $this->error("{$label}: falló el respaldo. El detalle está en el log.");

            return false;
        }
    }

    private function backupDatabase(string $database, string $target): void
    {
        if ($database === '') {
            throw new RuntimeException('La base no tiene nombre.');
        }

        $name = Str::random(16);
        $options = "{$this->workDir}/{$name}.cnf";
        $sql = "{$this->workDir}/{$name}.sql";

        try {
            $this->writeOptionsFile($options);

            $result = Process::timeout((int) config('backup.timeout'))->run([
                (string) config('backup.mysqldump'),
                // Tiene que ser la primera opción (lo exige mysqldump).
                "--defaults-extra-file={$options}",
                '--single-transaction',
                '--routines',
                '--triggers',
                '--hex-blob',
                // Sin el privilegio PROCESS, que el usuario de la aplicación no tiene (MySQL 8 en adelante).
                '--no-tablespaces',
                // Sin `SET @@SESSION.SQL_LOG_BIN` ni `SET @@GLOBAL.GTID_PURGED`, que mysqldump agrega con GTID activo (el
                // valor por defecto de MySQL 9.7): exigen SUPER o SYSTEM_VARIABLES_ADMIN, y sin ellos el usuario de la
                // aplicación no puede importar el volcado al restaurar (historial 2.124).
                '--set-gtid-purged=OFF',
                '--default-character-set=utf8mb4',
                "--result-file={$sql}",
                $database,
            ]);

            if ($result->failed()) {
                throw new RuntimeException('mysqldump terminó con código '.$result->exitCode().': '.Str::limit(trim($result->errorOutput()), 500));
            }

            if (! is_file($sql) || filesize($sql) === 0) {
                throw new RuntimeException('mysqldump no generó el volcado.');
            }

            $this->upload($this->gzip($sql), $target);
        } finally {
            @unlink($options);
            @unlink($sql);
            @unlink("{$sql}.gz");
        }
    }

    /**
     * Credenciales de la conexión central (la de la aplicación, que también llega a las bases de taller).
     */
    private function writeOptionsFile(string $path): void
    {
        $connection = config('database.connections.central');
        $quote = fn (mixed $value) => '"'.addcslashes((string) $value, '"\\').'"';

        $lines = ['[client]', 'user='.$quote($connection['username'] ?? ''), 'password='.$quote($connection['password'] ?? '')];

        if (($connection['unix_socket'] ?? '') !== '') {
            $lines[] = 'socket='.$quote($connection['unix_socket']);
        } else {
            $lines[] = 'host='.$quote($connection['host'] ?? '127.0.0.1');
            $lines[] = 'port='.(int) ($connection['port'] ?? 3306);
        }

        // Se crea vacío y con permisos 600 antes de escribir la contraseña.
        if (file_put_contents($path, '') === false || ! chmod($path, 0600) || file_put_contents($path, implode("\n", $lines)."\n") === false) {
            throw new RuntimeException('No se pudo escribir el archivo de opciones de mysqldump.');
        }
    }

    private function gzip(string $path): string
    {
        $target = "{$path}.gz";
        $in = fopen($path, 'rb');
        $out = gzopen($target, 'wb6');

        if ($in === false || $out === false) {
            throw new RuntimeException('No se pudo comprimir el volcado.');
        }

        try {
            while (! feof($in)) {
                gzwrite($out, (string) fread($in, 1024 * 1024));
            }
        } finally {
            fclose($in);
            gzclose($out);
        }

        return $target;
    }

    /**
     * Comprime una carpeta en un `.tar.gz` y lo sube. Una carpeta que no existe o está vacía no se sube.
     */
    private function backupDirectory(string $directory, string $target): bool
    {
        if (! is_dir($directory) || (new Filesystem)->allFiles($directory, true) === []) {
            return false;
        }

        $tar = "{$this->workDir}/".Str::random(16).'.tar';

        try {
            $archive = new PharData($tar);
            $archive->buildFromDirectory($directory);
            $archive->compress(Phar::GZ);
            // Libera los archivos antes de borrarlos (en Windows quedan bloqueados mientras el objeto exista).
            unset($archive);

            $this->upload("{$tar}.gz", $target);
        } finally {
            @unlink($tar);
            @unlink("{$tar}.gz");
        }

        return true;
    }

    private function storageRoot(string $disk, Tenant $tenant): string
    {
        return str_replace(TenantStorage::PLACEHOLDER, (string) $tenant->id, (string) config("filesystems.disks.{$disk}.root"));
    }

    private function upload(string $path, string $target): void
    {
        $stream = fopen($path, 'rb');

        if ($stream === false) {
            throw new RuntimeException('No se pudo leer el archivo a subir.');
        }

        try {
            $uploaded = Storage::disk((string) config('backup.disk'))->writeStream($target, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($uploaded === false) {
            throw new RuntimeException("No se pudo subir {$target} al disco de respaldos.");
        }
    }
}
