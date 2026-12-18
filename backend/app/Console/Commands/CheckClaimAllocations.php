<?php

namespace App\Console\Commands;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Services\AllocationIntegrityService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Revisa las invariantes del reparto (SIN-05, historial 2.184) en la base de cada taller con base de datos, o de uno con
 * --tenant. Solo lectura: informa los hallazgos y no corrige nada (la corrección es D-01b). Termina con código 1 si hay
 * algún hallazgo, si el taller no existe o si una base no se pudo revisar. Al terminar deja el taller que estaba activo.
 */
class CheckClaimAllocations extends Command
{
    protected $signature = 'claims:check-allocations {--tenant= : Id del taller (por defecto, todos los que tienen base)}';

    protected $description = 'Revisa que ninguna porción del reparto de un siniestro esté facturada dos veces (solo lectura)';

    public function handle(AllocationIntegrityService $integrity): int
    {
        $id = $this->option('tenant');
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

        $previous = Tenant::current();
        $failed = false;

        try {
            foreach ($tenants as $tenant) {
                $label = "Taller #{$tenant->id} ({$tenant->name})";

                try {
                    $tenant->makeCurrent();
                    $findings = $integrity->findings();
                } catch (Throwable $e) {
                    $this->error("{$label}: no se pudo revisar: {$e->getMessage()}");
                    $failed = true;

                    continue;
                }

                if ($findings === []) {
                    $this->info("{$label}: sin hallazgos.");

                    continue;
                }

                $failed = true;
                $this->warn("{$label}: ".count($findings).' hallazgo(s).');
                $this->table(['Invariante', 'Siniestro', 'OT', 'Versión', 'Detalle'], array_map(fn (array $f) => [
                    $f['invariant'], $f['claim'] ?? '—', $f['work_order'] ?? '—', $f['version'] ?? '—', $f['detail'],
                ], $findings));
            }
        } finally {
            $previous ? $previous->makeCurrent() : Tenant::forgetCurrent();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
