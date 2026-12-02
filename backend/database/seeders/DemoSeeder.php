<?php

namespace Database\Seeders;

use App\Models\Tenant;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Datos de ejemplo por escenarios (historial 2.116; reglas 6.35): usuarios de cada rol, mecánicos, proveedores,
 * repuestos y stock, compras, clientes, aseguradoras, vehículos y el flujo completo del taller (`ExampleScenarios`),
 * con su facturación, timbrado ficticio, cobros y avisos. Necesita el catálogo (CatalogSeeder) ya sembrado.
 *
 * Nunca en un taller comercial: en producción solo corre en un taller marcado como demo (`tenants.is_demo`, que se fija
 * en el alta con `tenants:create --demo`). Ahí, además, la cola descarta los trabajos y el correo queda en memoria
 * mientras siembra: los avisos de ejemplo van a direcciones ficticias y no deben salir por el proveedor real.
 */
class DemoSeeder extends Seeder
{
    /**
     * Nombre de la conexión de cola que descarta los trabajos mientras se siembra la demo en producción.
     */
    private const DISCARD_QUEUE = 'demo-discard';

    public function run(): void
    {
        self::ensureAllowed(Tenant::current());

        $seed = fn () => $this->call($this->seeders());

        app()->environment('production') ? self::withoutRealDelivery($seed) : $seed();
    }

    /**
     * @throws RuntimeException si el taller no puede recibir la demo
     */
    public static function ensureAllowed(?Tenant $tenant): void
    {
        if ($tenant === null) {
            throw new RuntimeException('La demo se siembra en un taller activo.');
        }

        if (app()->environment('production') && ! $tenant->is_demo) {
            throw new RuntimeException("El taller #{$tenant->id} ({$tenant->name}) no es de demostración: los datos de "
                .'ejemplo no se cargan en un taller comercial. Una demo se crea con tenants:create --demo.');
        }
    }

    /**
     * Corre `$seed` con la cola descartando los trabajos y el correo en memoria, y restaura la configuración al terminar.
     */
    public static function withoutRealDelivery(callable $seed): void
    {
        $previous = config()->getMany(['queue.default', 'mail.default']);

        config([
            'queue.connections.'.self::DISCARD_QUEUE => ['driver' => 'null'],
            'queue.default' => self::DISCARD_QUEUE,
            'mail.default' => 'array',
        ]);

        try {
            $seed();
        } finally {
            config($previous);
        }
    }

    /**
     * @return array<int, class-string>
     */
    private function seeders(): array
    {
        return [
            AdminUserSeeder::class,
            MechanicSeeder::class,
            // Ejemplos inactivos del catálogo: un servicio y una plantilla de diagnóstico.
            ServiceSeeder::class,
            DiagnosticItemTemplateSeeder::class,
            // Repuestos y stock antes del flujo del taller: los presupuestos y las OT los usan.
            SupplierSeeder::class,
            PartSeeder::class,
            InventorySeeder::class,
            // Compras antes del flujo del taller: el kardex se carga en orden cronológico.
            PurchaseSeeder::class,
            SupplierPaymentSeeder::class,
            ClientsSeeder::class,
            InsurerSeeder::class,
            VehiclesSeeder::class,
            // Flujo del taller por escenarios (ExampleScenarios).
            ReceptionSeeder::class,
            ClaimSeeder::class,
            ClaimDocumentSeeder::class,
            DiagnosticSeeder::class,
            DiagnosticItemSeeder::class,
            DiagnosticItemPhotoSeeder::class,
            BudgetSeeder::class,
            BudgetItemSeeder::class,
            WorkOrderSeeder::class,
            AllocationSeeder::class,
            ReceptionCancellationSeeder::class,
            // Facturación, cobro y entrega de los trabajos terminados.
            InvoiceStampSeeder::class,
            InvoiceSeeder::class,
            AllocationInvoiceSeeder::class,
            PaymentSeeder::class,
            CreditNoteSeeder::class,
            WithholdingSeeder::class,
            VehicleDeliverySeeder::class,
            // Ajustes de los últimos días, después de todos los consumos.
            InventoryAdjustmentSeeder::class,
            // Mantenimientos, comisiones liquidadas y estados de los avisos (al final: usan todo lo anterior).
            VehicleMaintenanceSeeder::class,
            CommissionSeeder::class,
            NotificationSeeder::class,
        ];
    }
}
