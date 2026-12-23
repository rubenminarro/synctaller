<?php

namespace Tests\Feature\Tenancy;

use App\Console\Commands\CheckIntegrity;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesTenantDatabases;
use Tests\TestCase;

/**
 * `integrity:check --database` (VAL-05, reglas 6.57): revisa una copia restaurada de un taller sin tocar su registro en
 * la central, y el motor rechaza toda escritura durante la revisión. En la suite `SQLite`: la copia es otra base de
 * taller, un archivo `.sqlite` que termina en `_val`.
 */
class IntegrityCheckDatabaseTest extends TestCase
{
    use RefreshDatabase;
    use UsesTenantDatabases;

    protected $connectionsToTransact = ['sqlite'];

    protected function tearDown(): void
    {
        Tenant::forgetCurrent();

        parent::tearDown();
    }

    private function tenant(): Tenant
    {
        return Tenant::create(['name' => 'Taller val05', 'domain' => 'val05.localhost', 'database' => $this->tenantDatabase('val05')]);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function check(Tenant $tenant, string $database): array
    {
        $code = Artisan::call('integrity:check', ['--tenant' => $tenant->id, '--database' => $database]);

        return [$code, Artisan::output()];
    }

    public function test_it_checks_the_copy_and_leaves_the_workshop_on_its_database(): void
    {
        $tenant = $this->tenant();
        $copy = $this->tenantDatabase('val05_copia_val');
        $invoice = $this->overpaidInvoice($tenant, $copy);

        [$code, $output] = $this->check($tenant, $copy);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString("Taller #{$tenant->id} (Taller val05), copia {$copy}: 1 hallazgo(s).", $output);
        $this->assertStringContainsString("Factura #{$invoice}", $output);
        $this->assertStringContainsString('Saldo negativo: -500.00', $output);
        $this->assertSame($this->tenantDatabase('val05'), $tenant->fresh()->database);
        $this->assertNull(Tenant::current());

        // La base del taller no tiene esa factura: revisada por su base, no hay hallazgos.
        $this->assertSame(0, Artisan::call('integrity:check', ['--tenant' => $tenant->id]), Artisan::output());
    }

    public function test_it_refuses_a_database_that_is_not_a_copy(): void
    {
        $tenant = $this->tenant();
        $other = Tenant::create(['name' => 'Otro', 'domain' => 'otro-val05.localhost', 'database' => $this->tenantDatabase('otro_val')]);

        $cases = [
            database_path('testing-tenant-val05-copia.sqlite') => 'la copia debe terminar en _val',
            $tenant->database => 'la copia no puede ser la base del taller',
            $other->database => "la base es la del taller #{$other->id}.",
            database_path('testing-tenant-inexistente_val.sqlite') => 'no existe o está vacía',
            database_path('copia_val') => 'La base debe ser la ruta de un archivo .sqlite',
        ];

        foreach ($cases as $database => $message) {
            [$code, $output] = $this->check($tenant, $database);

            $this->assertSame(1, $code, $database);
            $this->assertStringContainsString($message, $output, $database);
        }
    }

    public function test_the_engine_rejects_writes_during_the_check(): void
    {
        $tenant = $this->tenant();
        $tenant->makeCurrent();
        $command = app(CheckIntegrity::class);

        try {
            $command->readOnly(fn () => DB::table('brands')->insert(['name' => 'Escritura', 'created_at' => now(), 'updated_at' => now()]));
            $this->fail('La revisión pudo escribir en la base del taller.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('readonly', strtolower(str_replace(['-', ' '], '', $e->getMessage())));
        }

        // Al terminar, la base vuelve a aceptar escrituras.
        DB::table('brands')->insert(['name' => 'Después de la revisión', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue(DB::table('brands')->where('name', 'Después de la revisión')->exists());
    }

    /**
     * Una factura emitida de 1.000 con un cobro de 1.500, por filas, en la copia. Devuelve su id.
     */
    private function overpaidInvoice(Tenant $tenant, string $copy): int
    {
        (clone $tenant)->forceFill(['database' => $copy])->makeCurrent();

        try {
            $now = now();
            $times = ['created_at' => $now, 'updated_at' => $now];
            $user = User::create(['name' => 'val05', 'first_name' => 'Val', 'last_name' => 'Cinco', 'email' => 'val05@copia.test', 'password' => bcrypt('password')])->id;
            $client = DB::table('clients')->insertGetId(['document_number' => '1234567', 'first_name' => 'Cliente', 'last_name' => 'Copia', 'phone' => '0981000000', 'email' => 'cliente@copia.test', ...$times]);
            $brand = DB::table('brands')->insertGetId(['name' => 'Marca', ...$times]);
            $model = DB::table('vehicle_models')->insertGetId(['brand_id' => $brand, 'name' => 'Modelo', ...$times]);
            $vehicle = DB::table('vehicles')->insertGetId(['client_id' => $client, 'brand_id' => $brand, 'vehicle_model_id' => $model, ...$times]);
            $reception = DB::table('receptions')->insertGetId(['client_id' => $client, 'vehicle_id' => $vehicle, 'reception_date' => $now->toDateString(), ...$times]);
            $budget = DB::table('budgets')->insertGetId(['reception_id' => $reception, 'created_by' => $user, 'code' => 'BUD-0001', ...$times]);
            $mechanic = DB::table('mechanics')->insertGetId(['user_id' => $user, 'employee_code' => 'MEC-1', ...$times]);
            $workOrder = DB::table('work_orders')->insertGetId(['reception_id' => $reception, 'budget_id' => $budget, 'mechanic_id' => $mechanic, 'created_by' => $user, 'code' => 'OT-0001', ...$times]);
            $invoice = DB::table('invoices')->insertGetId([
                'work_order_id' => $workOrder, 'client_id' => $client, 'customer_name' => 'Cliente Copia', 'number' => '001-001-0000001',
                'status' => 'issued', 'condition' => 'cash', 'issue_date' => $now->toDateString(), 'total' => '1000.00',
                'issuer_snapshot' => '{}', 'created_by' => $user, ...$times,
            ]);
            DB::table('payments')->insert(['invoice_id' => $invoice, 'payment_date' => $now->toDateString(), 'amount' => '1500.00', 'method' => 'transfer', 'status' => 'registered', 'created_by' => $user, ...$times]);

            return $invoice;
        } finally {
            Tenant::forgetCurrent();
        }
    }
}
