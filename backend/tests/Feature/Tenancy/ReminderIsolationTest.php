<?php

namespace Tests\Feature\Tenancy;

use App\Enums\ClientNotificationType;
use App\Enums\InternalNotificationType;
use App\Mail\ClientNotificationMail;
use App\Models\SystemSetting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\UsesTenantDatabases;
use Tests\TestCase;

/**
 * VAL-04 (docs/diseno-val.md): los avisos de timbrado y de cobranza de un taller no salen de otro. A diferencia de
 * ReminderCommandTest, que reemplaza el trabajo, acá corren los avisos reales (`NotificationReminderService`) en dos
 * talleres con los mismos ids: un aviso que leyera la base o la configuración del otro taller se notaría.
 *
 * La cola es la de producción, `database` en la central, y la procesa un worker en el mismo proceso, como en
 * ReminderCommandTest: con `sync` el job correría en el taller que dejó activo el comando y no se probaría que el worker
 * prepara el suyo. El taller de prueba (TestCase) queda en mantenimiento para que el comando no lo recorra.
 */
class ReminderIsolationTest extends TestCase
{
    use RefreshDatabase;
    use UsesTenantDatabases;

    protected $connectionsToTransact = ['sqlite'];

    protected function setUp(): void
    {
        parent::setUp();

        // La cola y la cache de producción, en la central. La cache `array` de los tests se vacía al cambiar de taller.
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        Tenant::forgetCurrent();
        Tenant::whereKey(self::TEST_TENANT_ID)->update(['maintenance' => true]);
    }

    protected function tearDown(): void
    {
        Tenant::forgetCurrent();

        parent::tearDown();
    }

    public function test_each_tenant_sends_only_its_own_stamp_and_collection_reminders(): void
    {
        Mail::fake();
        $this->travelTo('2026-11-02 09:00:00');

        // A: timbrado por vencer con su umbral (30 días), factura al día y gestión agendada para más adelante; su propio
        // remitente de email. B: el mismo timbrado con un umbral de 5 días, la factura de la aseguradora vencida y la
        // gestión agendada para hoy; sin remitente propio.
        $a = $this->tenant('val04-a', [
            'notifications.invoice_stamp_alert_days' => '30',
            'mail.from.name' => 'Remitente del taller A',
        ]);
        $b = $this->tenant('val04-b', ['notifications.invoice_stamp_alert_days' => '5']);
        $idsA = $this->workshop($a, dueInDays: 60, contactInDays: 3);
        $idsB = $this->workshop($b, dueInDays: -10, contactInDays: 0);

        $this->assertSame($idsA, $idsB, 'Los dos talleres tienen los mismos ids.');

        $this->artisan('notifications:send-reminders', ['--tenant' => [$a->id, $b->id]])->assertSuccessful();
        $this->assertNull(Tenant::current());
        $this->workQueue();

        // A: solo el aviso de timbrado.
        $this->inTenant($a, function () use ($idsA) {
            $this->assertSame(1, $this->internal($idsA['cashier'], InternalNotificationType::INVOICE_STAMP_ALERT));
            $this->assertSame(0, $this->internal($idsA['cashier'], InternalNotificationType::COLLECTION_FOLLOW_UP));
            $this->assertNotNull(DB::table('invoice_stamps')->where('id', $idsA['stamp'])->value('expiry_alerted_at'));
            $this->assertNull(DB::table('collection_actions')->where('id', $idsA['action'])->value('reminded_at'));
            $this->assertSame(0, DB::table('client_notifications')->count());
        });

        // B: el aviso de la factura de la aseguradora y el seguimiento de cobranza; con su umbral, el timbrado no avisa.
        $this->inTenant($b, function () use ($idsB) {
            $this->assertSame(0, $this->internal($idsB['cashier'], InternalNotificationType::INVOICE_STAMP_ALERT));
            $this->assertSame(1, $this->internal($idsB['cashier'], InternalNotificationType::COLLECTION_FOLLOW_UP));
            $this->assertNull(DB::table('invoice_stamps')->where('id', $idsB['stamp'])->value('expiry_alerted_at'));
            $this->assertNotNull(DB::table('collection_actions')->where('id', $idsB['action'])->value('reminded_at'));
            $this->assertSame(
                [['type' => ClientNotificationType::INSURER_INVOICE_OVERDUE->value, 'status' => 'sent', 'error' => null]],
                DB::table('client_notifications')->get(['type', 'status', 'error'])->map(fn ($row) => (array) $row)->all()
            );
        });

        // El email sale una sola vez, a la aseguradora de B y con el remitente de B, no el de A.
        Mail::assertSent(ClientNotificationMail::class, 1);
        Mail::assertSent(ClientNotificationMail::class, function (ClientNotificationMail $mail) {
            return $mail->hasTo('aseguradora@val04-b.test')
                && $mail->envelope()->from->name === config('mail.from.name')
                && $mail->envelope()->from->name !== 'Remitente del taller A';
        });
        $this->assertNull(Tenant::current());
    }

    /**
     * Un taller con su base y sus ajustes guardados.
     *
     * @param  array<string, string>  $settings
     */
    private function tenant(string $name, array $settings): Tenant
    {
        $tenant = Tenant::create(['name' => "Taller {$name}", 'domain' => "{$name}.localhost", 'database' => $this->tenantDatabase($name)]);

        $this->inTenant($tenant, function () use ($settings) {
            foreach ($settings as $key => $value) {
                SystemSetting::updateOrCreate(['key' => $key], ['value' => $value]);
            }
        });

        return $tenant;
    }

    /**
     * El mismo esqueleto en cada taller: un cajero, un timbrado que vence en 20 días, una aseguradora con una factura a
     * crédito y una gestión de cobranza del cajero. Por filas, sin servicios: el test es del aislamiento, no del alta.
     *
     * @return array{cashier: int, stamp: int, invoice: int, action: int}
     */
    private function workshop(Tenant $tenant, int $dueInDays, int $contactInDays): array
    {
        return $this->inTenant($tenant, function () use ($tenant, $dueInDays, $contactInDays) {
            $domain = str_replace('Taller ', '', $tenant->name);
            $now = now();
            $times = ['created_at' => $now, 'updated_at' => $now];

            $cashier = User::create([
                'name' => "cajero_{$domain}",
                'first_name' => 'Cajero',
                'last_name' => $domain,
                'email' => "cajero@{$domain}.test",
                'password' => bcrypt('password'),
            ]);
            $cashier->assignRole('cajero');

            $stamp = DB::table('invoice_stamps')->insertGetId([
                'stamp_number' => '12345678',
                'establishment' => '001',
                'expedition_point' => '001',
                'valid_from' => $now->copy()->subYear()->toDateString(),
                'valid_until' => $now->copy()->addDays(20)->toDateString(),
                'is_active' => true,
                ...$times,
            ]);

            $client = DB::table('clients')->insertGetId([
                'document_number' => '80012345-6',
                'business_name' => "Aseguradora {$domain}",
                'phone' => '021000000',
                'email' => "aseguradora@{$domain}.test",
                ...$times,
            ]);
            DB::table('insurers')->insert([
                'client_id' => $client,
                'code' => 'ASE-0001',
                'notify_invoice_due_soon' => true,
                'notify_invoice_overdue' => true,
                ...$times,
            ]);

            $brand = DB::table('brands')->insertGetId(['name' => 'Marca', ...$times]);
            $model = DB::table('vehicle_models')->insertGetId(['brand_id' => $brand, 'name' => 'Modelo', ...$times]);
            $vehicle = DB::table('vehicles')->insertGetId(['client_id' => $client, 'brand_id' => $brand, 'vehicle_model_id' => $model, ...$times]);
            $reception = DB::table('receptions')->insertGetId(['client_id' => $client, 'vehicle_id' => $vehicle, 'reception_date' => $now->toDateString(), ...$times]);
            $budget = DB::table('budgets')->insertGetId(['reception_id' => $reception, 'created_by' => $cashier->id, 'code' => 'BUD-0001', ...$times]);
            $mechanic = DB::table('mechanics')->insertGetId(['user_id' => $cashier->id, 'employee_code' => 'MEC-1', ...$times]);
            $workOrder = DB::table('work_orders')->insertGetId([
                'reception_id' => $reception,
                'budget_id' => $budget,
                'mechanic_id' => $mechanic,
                'created_by' => $cashier->id,
                'code' => 'OT-0001',
                ...$times,
            ]);

            $invoice = DB::table('invoices')->insertGetId([
                'work_order_id' => $workOrder,
                'client_id' => $client,
                'customer_name' => "Aseguradora {$domain}",
                'customer_tax_id' => '80012345-6',
                'number' => '001-001-0000001',
                'status' => 'issued',
                'condition' => 'credit',
                'issue_date' => $now->copy()->subDays(40)->toDateString(),
                'due_date' => $now->copy()->addDays($dueInDays)->toDateString(),
                'total' => '1100000.00',
                'created_by' => $cashier->id,
                ...$times,
            ]);

            $action = DB::table('collection_actions')->insertGetId([
                'client_id' => $client,
                'contacted_at' => $now->copy()->subDay(),
                'channel' => 'phone',
                'result' => 'no_answer',
                'next_contact_date' => $now->copy()->addDays($contactInDays)->toDateString(),
                'follow_up_status' => 'pending',
                'created_by' => $cashier->id,
                ...$times,
            ]);

            return ['cashier' => $cashier->id, 'stamp' => $stamp, 'invoice' => $invoice, 'action' => $action];
        });
    }

    /**
     * Procesa la cola de la central hasta vaciarla: el job de cada taller y, después, el email que registró B.
     */
    private function workQueue(): void
    {
        for ($i = 0; $i < 10 && DB::connection('central')->table('jobs')->exists(); $i++) {
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
        }

        $this->assertFalse(DB::connection('central')->table('jobs')->exists(), 'La cola quedó con trabajos.');
        $this->assertSame(0, DB::connection('central')->table('failed_jobs')->count(), 'Un trabajo falló.');
    }

    private function internal(int $userId, InternalNotificationType $type): int
    {
        return DB::table('notifications')->where('notifiable_id', $userId)->where('type', $type->value)->count();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inTenant(Tenant $tenant, callable $callback): mixed
    {
        $tenant->makeCurrent();

        try {
            return $callback();
        } finally {
            Tenant::forgetCurrent();
        }
    }
}
