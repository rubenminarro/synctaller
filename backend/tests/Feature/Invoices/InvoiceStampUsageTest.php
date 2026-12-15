<?php

namespace Tests\Feature\Invoices;

use App\Models\InvoiceStamp;
use App\Models\User;
use App\Services\NotificationReminderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * FAC-02: rango del timbrado, datos de uso, umbrales del taller y aviso interno por umbral.
 */
class InvoiceStampUsageTest extends InvoiceTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->actingAsAdmin();
    }

    public function test_usage_data_of_a_range_that_does_not_start_at_one(): void
    {
        $stamp = $this->createStamp(['next_number' => 101, 'last_number' => 200])->assertCreated()->json('data');

        $this->assertSame(101, $stamp['first_number']);
        $this->assertSame(200, $stamp['last_number']);
        $this->assertNull($stamp['last_used_number']);
        $this->assertSame(100, $stamp['available_numbers']);
        $this->assertEquals(0, $stamp['usage_percent']);
        $this->assertSame(['expiry' => false, 'usage' => false], $stamp['alerts']);

        foreach ([1, 2] as $ignored) {
            $invoice = $this->readyInvoice();
            $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk();
        }

        $stamp = $this->getJson('/api/invoice-stamps')->json('data.0');

        $this->assertSame(102, $stamp['last_used_number']);
        $this->assertSame(98, $stamp['available_numbers']);
        $this->assertEquals(2, $stamp['usage_percent']);
        $this->assertSame((int) now()->startOfDay()->diffInDays(now()->addYear()->startOfDay()), $stamp['days_to_expiry']);
    }

    public function test_without_a_final_number_there_is_no_usage(): void
    {
        $stamp = $this->createStamp()->assertCreated()->json('data');

        $this->assertNull($stamp['last_number']);
        $this->assertNull($stamp['available_numbers']);
        $this->assertNull($stamp['usage_percent']);
        $this->assertSame(1, $stamp['first_number']);
    }

    public function test_the_final_number_cannot_be_before_the_numbers_already_used(): void
    {
        $this->createStamp(['next_number' => 50, 'last_number' => 49])
            ->assertStatus(422)->assertJsonPath('error_code', 'INVOICE_STAMP_INVALID_RANGE');
        $this->createStamp(['last_number' => 10000000])
            ->assertUnprocessable()->assertJsonValidationErrors('last_number');

        $stamp = $this->createStamp(['next_number' => 50, 'last_number' => 50])->assertCreated()->json('data');
        DB::table('invoice_stamps')->where('id', $stamp['id'])->update(['next_number' => 60]);

        $this->patchJson("/api/invoice-stamps/{$stamp['id']}", ['last_number' => 58])
            ->assertStatus(422)->assertJsonPath('error_code', 'INVOICE_STAMP_INVALID_RANGE');
        $this->patchJson("/api/invoice-stamps/{$stamp['id']}", ['last_number' => 59])
            ->assertOk()->assertJsonPath('data.available_numbers', 0);
        $this->patchJson("/api/invoice-stamps/{$stamp['id']}", ['last_number' => null])
            ->assertOk()->assertJsonPath('data.usage_percent', null);
    }

    public function test_issuing_stops_at_the_final_number(): void
    {
        $stamp = $this->createStamp(['last_number' => 1])->assertCreated()->json('data');

        $first = $this->readyInvoice();
        $this->postJson("/api/invoices/{$first['id']}/issue")->assertOk()->assertJsonPath('data.number', '001-001-0000001');

        $second = $this->readyInvoice();
        $this->postJson("/api/invoices/{$second['id']}/issue")
            ->assertStatus(422)->assertJsonPath('error_code', 'INVOICE_STAMP_EXHAUSTED');

        $this->assertSame(2, (int) DB::table('invoice_stamps')->where('id', $stamp['id'])->value('next_number'));
    }

    public function test_expiry_alert_once_to_admin_and_cashier_and_again_after_a_change(): void
    {
        $cashier = $this->user('cajero');
        $receptionist = $this->user('recepcionista');
        $stamp = $this->createStamp(['valid_until' => now()->addDays(20)->toDateString()])->assertCreated()
            ->assertJsonPath('data.alerts.expiry', true)->json('data');

        $this->assertSame(1, $this->reminders()->invoiceStampReminders());
        $this->assertSame(0, $this->reminders()->invoiceStampReminders());

        foreach ([$this->admin, $cashier] as $user) {
            $notification = $user->notifications()->sole();
            $this->assertSame('invoice_stamp_alert', $notification->type);
            $this->assertSame('Timbrado por vencer', $notification->data['title']);
            $this->assertStringContainsString('quedan 20 día(s)', $notification->data['message']);
            $this->assertSame(['type' => 'invoice_stamp', 'id' => $stamp['id'], 'code' => '12345678'], $notification->data['subject']);
        }
        $this->assertSame(0, $receptionist->notifications()->count());

        // Cambiar la vigencia vuelve a habilitar el aviso.
        $this->patchJson("/api/invoice-stamps/{$stamp['id']}", ['valid_until' => now()->addDays(25)->toDateString()])->assertOk();
        $this->assertSame(1, $this->reminders()->invoiceStampReminders());
        $this->assertSame(2, $cashier->notifications()->count());
    }

    public function test_usage_alert_from_the_threshold_and_not_for_inactive_stamps(): void
    {
        $cashier = $this->user('cajero');
        $stamp = $this->createStamp(['last_number' => 5])->assertCreated()->json('data');
        $this->createStamp(['stamp_number' => '87654321', 'establishment' => '002', 'last_number' => 5, 'is_active' => false])
            ->assertCreated();
        DB::table('invoice_stamps')->update(['next_number' => 4]);

        $this->assertSame(0, $this->reminders()->invoiceStampReminders());

        DB::table('invoice_stamps')->update(['next_number' => 5]);
        $this->getJson('/api/invoice-stamps')->assertJsonPath('data.0.usage_percent', 80)->assertJsonPath('data.0.alerts.usage', true)
            ->assertJsonPath('data.1.is_active', false)->assertJsonPath('data.1.alerts.usage', false);

        $this->assertSame(1, $this->reminders()->invoiceStampReminders());
        $notification = $cashier->notifications()->sole();
        $this->assertSame('Timbrado por agotarse', $notification->data['title']);
        $this->assertStringContainsString('usó el 80 % de su numeración: quedan 1 número(s)', $notification->data['message']);

        // Un número final nuevo vuelve a habilitar el aviso.
        $this->patchJson("/api/invoice-stamps/{$stamp['id']}", ['last_number' => 100])->assertOk();
        $this->assertNull(InvoiceStamp::find($stamp['id'])->usage_alerted_at);
    }

    public function test_the_thresholds_are_workshop_settings(): void
    {
        $this->getJson('/api/system-settings/workshop')
            ->assertJsonPath('data.invoice_stamp_alert_days', 30)
            ->assertJsonPath('data.invoice_stamp_alert_usage_percent', 80);

        $this->createStamp(['valid_until' => now()->addDays(20)->toDateString(), 'last_number' => 10])->assertCreated();
        DB::table('invoice_stamps')->update(['next_number' => 6]);

        $this->patchJson('/api/system-settings/workshop', ['invoice_stamp_alert_days' => 10, 'invoice_stamp_alert_usage_percent' => 50])
            ->assertOk();
        $this->getJson('/api/invoice-stamps')
            ->assertJsonPath('data.0.alerts.expiry', false)
            ->assertJsonPath('data.0.alerts.usage', true);

        $this->patchJson('/api/system-settings/workshop', ['invoice_stamp_alert_usage_percent' => 101])
            ->assertUnprocessable()->assertJsonValidationErrors('invoice_stamp_alert_usage_percent');
    }

    public function test_the_migration_takes_the_first_number_from_the_invoices(): void
    {
        $used = $this->createStamp(['next_number' => 300])->assertCreated()->json('data');
        $unused = $this->createStamp(['stamp_number' => '87654321', 'establishment' => '002', 'next_number' => 40])
            ->assertCreated()->json('data');
        foreach (['001-001-0000305', '001-001-0000301'] as $number) {
            $invoice = $this->readyInvoice();
            DB::table('invoices')->where('id', $invoice['id'])->update(['invoice_stamp_id' => $used['id'], 'number' => $number]);
        }

        $migration = require database_path('migrations/0001_01_01_000084_add_usage_control_to_invoice_stamps.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('invoice_stamps', 'first_number'));
        $migration->up();

        $this->assertSame(301, (int) DB::table('invoice_stamps')->where('id', $used['id'])->value('first_number'));
        $this->assertSame(40, (int) DB::table('invoice_stamps')->where('id', $unused['id'])->value('first_number'));
        $this->assertNull(DB::table('invoice_stamps')->where('id', $used['id'])->value('last_number'));
    }

    private function reminders(): NotificationReminderService
    {
        return app(NotificationReminderService::class);
    }

    private function user(string $role): User
    {
        return User::create([
            'name' => $role.'_'.Str::random(6),
            'first_name' => 'Test',
            'last_name' => ucfirst($role),
            'email' => Str::random(10).'@test.local',
            'password' => bcrypt('password'),
        ])->assignRole($role);
    }
}
