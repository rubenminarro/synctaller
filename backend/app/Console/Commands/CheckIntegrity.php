<?php

namespace App\Console\Commands;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Multitenancy\TenantDatabase;
use App\Services\IntegrityCheckService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Revisiones de integridad de cada taller con base, o de uno con --tenant (VAL-05, reglas 6.57). Con --database revisa
 * una copia restaurada de ese taller (`synctaller_<taller>_val`, runbook "Revisar la integridad de un taller") sin tocar
 * el registro del taller en la central: la copia se activa solo en memoria, como en `tenants:restore`.
 *
 * Solo lectura: cada taller se revisa dentro de una transacción que siempre se revierte y, en MySQL, de solo lectura
 * (SQLite: `query_only`), así que el motor rechaza cualquier escritura. Termina con código 1 si hay algún hallazgo, si el
 * taller no existe o si una base no se pudo revisar. Al terminar deja el taller que estaba activo.
 */
class CheckIntegrity extends Command
{
    protected $signature = 'integrity:check
        {--tenant= : Id del taller (por defecto, todos los que tienen base)}
        {--database= : Copia restaurada del taller a revisar en lugar de su base (exige --tenant; el nombre termina en _val)}';

    protected $description = 'Revisa saldos, reparto, efectivo sin sesión y copia del emisor de los talleres (solo lectura)';

    public function handle(IntegrityCheckService $integrity, TenantDatabase $databases): int
    {
        $id = $this->option('tenant');
        $database = trim((string) $this->option('database'));

        if ($database !== '' && ($id === null || $id === '')) {
            $this->error('--database exige --tenant: la copia es de un taller.');

            return self::FAILURE;
        }

        $tenants = $id !== null && $id !== ''
            ? Tenant::query()->whereKey((int) $id)->get()
            : Tenant::query()->where(fn ($query) => $query
                ->whereIn('status', [TenantStatus::ACTIVE, TenantStatus::SUSPENDED])
                ->orWhere(fn ($query) => $query->where('status', TenantStatus::CANCELLED)->whereNull('database_deleted_at')))
                ->orderBy('id')
                ->get();

        if ($tenants->isEmpty()) {
            $this->error($id ? "Taller #{$id}: no existe." : 'No hay talleres para revisar.');

            return self::FAILURE;
        }

        if ($database !== '') {
            if (($error = $this->refusal($tenants->first(), $database, $databases)) !== null) {
                $this->error("Taller #{$tenants->first()->id}: {$error}");

                return self::FAILURE;
            }

            // Solo en memoria: el taller sigue apuntando a su base en la central.
            $tenants = collect([(clone $tenants->first())->forceFill(['database' => $database])]);
        }

        $previous = Tenant::current();
        $failed = false;

        try {
            foreach ($tenants as $tenant) {
                $label = "Taller #{$tenant->id} ({$tenant->name})".($database !== '' ? ", copia {$database}" : '');

                try {
                    $tenant->makeCurrent();
                    $result = $this->readOnly(fn () => $integrity->run());
                } catch (Throwable $e) {
                    $this->error("{$label}: no se pudo revisar: {$e->getMessage()}");
                    $failed = true;

                    continue;
                }

                $this->report($label, $result);
                $failed = $failed || $result['findings'] !== [];
            }
        } finally {
            $previous ? $previous->makeCurrent() : Tenant::forgetCurrent();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Corre la revisión en una transacción de la base del taller que siempre se revierte, con el motor en solo lectura.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function readOnly(callable $callback): mixed
    {
        $connection = DB::connection(config('multitenancy.tenant_database_connection_name'));
        $sqlite = $connection->getDriverName() === 'sqlite';

        $connection->statement($sqlite ? 'PRAGMA query_only = ON' : 'SET SESSION TRANSACTION READ ONLY');
        $connection->beginTransaction();

        try {
            return $callback();
        } finally {
            $connection->rollBack();
            $connection->statement($sqlite ? 'PRAGMA query_only = OFF' : 'SET SESSION TRANSACTION READ WRITE');
        }
    }

    /**
     * Motivo por el que no se revisa la copia, o `null`. Solo mira la central y el servidor.
     */
    private function refusal(Tenant $tenant, string $database, TenantDatabase $databases): ?string
    {
        if (($error = $databases->invalidName($database) ?? $databases->outsideConvention($database)) !== null) {
            return $error;
        }

        if ($databases->same($database, $tenant->database) || $databases->isProtected($database)) {
            return 'la copia no puede ser la base del taller, la central ni la de la conexión por defecto.';
        }

        $name = $databases->isSqlite() ? basename($database, '.sqlite') : $database;

        if (! str_ends_with($name, '_val')) {
            return 'la copia debe terminar en _val, como synctaller_<taller>_val: así no se confunde con la base de un taller.';
        }

        $other = Tenant::query()->get()->first(fn (Tenant $candidate) => $databases->same($candidate->database, $database));

        if ($other !== null) {
            return "la base es la del taller #{$other->id}.";
        }

        if (! $databases->tableCount($database)) {
            return "la base {$database} no existe o está vacía.";
        }

        return null;
    }

    /**
     * @param  array{findings: list<array{check: string, document: string, detail: string}>, notes: list<array{check: string, kind: string, detail: string}>}  $result
     */
    private function report(string $label, array $result): void
    {
        if ($result['findings'] === []) {
            $this->info("{$label}: sin hallazgos.");
        } else {
            $this->warn("{$label}: ".count($result['findings']).' hallazgo(s).');
            $this->table(['Revisión', 'Documento', 'Detalle'], array_map(
                fn (array $finding) => [$finding['check'], $finding['document'], $finding['detail']],
                $result['findings']
            ));
        }

        $this->table(['Revisión', 'Tipo', 'Detalle'], array_map(
            fn (array $note) => [$note['check'], $note['kind'], $note['detail']],
            $result['notes']
        ));
    }
}
