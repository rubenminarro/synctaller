<?php

namespace Tests\Feature\Settings;

use App\Jobs\SendClientNotification;
use App\Mail\ClientNotificationMail;
use App\Models\AuditLog;
use App\Models\SystemSetting;
use App\Services\WorkshopSettingService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Tests\Feature\Invoices\InvoiceTestCase;

class WorkshopSettingsTest extends InvoiceTestCase
{
    private function patchSettings(array $data)
    {
        return $this->patchJson('/api/system-settings/workshop', $data);
    }

    public function test_without_saved_values_it_shows_the_env_defaults(): void
    {
        config(['company.name' => 'Taller del .env', 'mail.from.address' => 'env@mail.com.py']);
        $this->actingAsAdmin();

        $this->getJson('/api/system-settings/workshop')
            ->assertOk()
            ->assertJsonPath('data.company_name', 'Taller del .env')
            ->assertJsonPath('data.mail_from_address', 'env@mail.com.py')
            ->assertJsonPath('data.default_tax_rate', 10)
            ->assertJsonPath('data.reminders_at', '08:00')
            ->assertJsonPath('data.invoice_due_soon_days', 3)
            ->assertJsonPath('data.invoice_overdue_repeat_days', 7);

        $this->assertSame(0, SystemSetting::count());
    }

    public function test_saved_values_replace_the_defaults_in_every_request(): void
    {
        $this->actingAsAdmin();

        $this->patchSettings([
            'company_legal_name' => 'Taller Central S.A.',
            'company_tax_id' => '80000001-1',
            'mail_from_name' => 'Taller Central',
            'invoice_due_soon_days' => 5,
        ])->assertOk()
            ->assertJsonPath('data.company_legal_name', 'Taller Central S.A.')
            ->assertJsonPath('data.invoice_due_soon_days', 5)
            ->assertJsonPath('meta', null);

        // Otro request, como si fuera otro proceso: los datos salen de la base.
        config(['company.legal_name' => null, 'notifications.invoice_due_soon_days' => 3]);

        $this->getJson('/api/branding')->assertOk();

        $this->assertSame('Taller Central S.A.', config('company.legal_name'));
        $this->assertSame(5, config('notifications.invoice_due_soon_days'));
    }

    public function test_an_emptied_company_detail_is_saved_empty_and_does_not_return_to_the_env(): void
    {
        // Deuda #24: el alta (`tenants:create`) guarda vacíos estos datos para no mostrar los de la plataforma;
        // vaciarlos en Configuración tiene que dejar lo mismo. El '' llega como null (ConvertEmptyStringsToNull).
        config([
            'company.activity' => 'Actividad del .env', 'company.address' => 'Dirección del .env',
            'company.city' => 'Ciudad del .env', 'company.phone' => '021 000 000', 'company.email' => 'env@mail.com.py',
        ]);
        $this->actingAsAdmin();

        $this->patchSettings(['company_city' => 'Luque'])->assertJsonPath('data.company_city', 'Luque');

        $response = $this->patchSettings([
            'company_activity' => '', 'company_address' => null, 'company_city' => '',
            'company_phone' => null, 'company_email' => '',
        ])->assertOk();

        foreach (['activity', 'address', 'city', 'phone', 'email'] as $detail) {
            $response->assertJsonPath("data.company_{$detail}", '');
            $this->assertSame('', SystemSetting::get("company.{$detail}"));
        }

        // Otro request, como si fuera otro proceso: sigue vacío, no vuelve al .env.
        config(['company.city' => 'Ciudad del .env']);
        $this->getJson('/api/system-settings/workshop')->assertJsonPath('data.company_city', '');
    }

    public function test_the_company_name_legal_name_and_tax_id_cannot_be_emptied(): void
    {
        $this->actingAsAdmin();
        $this->patchSettings(['company_legal_name' => 'Taller Central S.A.'])->assertOk();

        foreach (['company_name', 'company_legal_name', 'company_tax_id'] as $field) {
            $this->patchSettings([$field => ''])
                ->assertUnprocessable()
                ->assertJsonPath('error_code', 'VALIDATION_ERROR')
                ->assertJsonValidationErrors([$field => 'El dato es obligatorio: encabeza los comprobantes.']);
        }

        $this->assertSame('Taller Central S.A.', SystemSetting::get('company.legal_name'));
    }

    public function test_an_emptied_tax_rate_sender_or_reminder_returns_to_the_env_default(): void
    {
        config(['mail.from.address' => 'env@mail.com.py']);
        $this->actingAsAdmin();

        $this->patchSettings(['mail_from_address' => 'taller@mail.com.py', 'default_tax_rate' => 5, 'reminders_at' => '09:30'])
            ->assertOk();

        $this->patchSettings(['mail_from_address' => '', 'default_tax_rate' => null, 'reminders_at' => null])
            ->assertOk()
            ->assertJsonPath('data.mail_from_address', 'env@mail.com.py')
            ->assertJsonPath('data.default_tax_rate', 10)
            ->assertJsonPath('data.reminders_at', '08:00');

        $this->assertFalse(SystemSetting::whereIn('key', [
            'mail.from.address', 'invoice.default_tax_rate', 'notifications.reminders_at',
        ])->exists());
    }

    public function test_a_zero_tax_rate_is_saved_and_not_taken_as_empty(): void
    {
        $this->actingAsAdmin();

        $this->patchSettings(['default_tax_rate' => 0])
            ->assertOk()
            ->assertJsonPath('data.default_tax_rate', 0);

        $this->assertSame('0', SystemSetting::get('invoice.default_tax_rate'));
    }

    public function test_the_tax_rate_applies_to_new_documents_and_warns_only_when_it_changes(): void
    {
        $this->actingAsAdmin();

        $this->patchSettings(['default_tax_rate' => 10])->assertOk()->assertJsonPath('meta', null);

        $this->patchSettings(['default_tax_rate' => 5])
            ->assertOk()
            ->assertJsonCount(1, 'meta.warnings');

        $invoice = $this->generateInvoice($this->completedWorkOrder());

        $this->assertSame(5, $invoice['items'][0]['tax_rate']['value']);
    }

    public function test_the_budget_pdf_shows_the_rate_it_was_calculated_with(): void
    {
        $this->actingAsAdmin();
        Mail::fake();

        $rates = [];
        View::composer('pdf.budget', function ($view) use (&$rates) {
            $rates[] = $view->getData()['taxRate'];
        });

        $items = [['type' => 'labor', 'description' => 'Mano de obra', 'quantity' => 1, 'unit_price' => 1000]];

        $before = $this->createBudgetWithItems($items);
        $this->approveBudget($before);

        $this->patchSettings(['default_tax_rate' => 5])->assertOk();

        $after = $this->createBudgetWithItems($items);
        $this->approveBudget($after);

        $rates = [];
        $this->get("/api/budgets/{$before}/pdf")->assertOk();
        $this->get("/api/budgets/{$after}/pdf")->assertOk();

        $this->assertSame([10, 5], $rates);
    }

    public function test_the_defaults_keep_the_same_totals(): void
    {
        $this->actingAsAdmin();

        $invoice = $this->generateInvoice($this->completedWorkOrder());

        $this->assertSame(10, $invoice['items'][0]['tax_rate']['value']);
    }

    public function test_it_rejects_invalid_values(): void
    {
        $this->actingAsAdmin();

        $this->patchSettings([])->assertUnprocessable()->assertJsonValidationErrors('settings');
        $this->patchSettings(['unknown' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('settings');
        $this->patchSettings(['default_tax_rate' => 7])->assertUnprocessable()->assertJsonValidationErrors('default_tax_rate');
        $this->patchSettings(['mail_from_address' => 'no-es-un-correo'])->assertUnprocessable()->assertJsonValidationErrors('mail_from_address');
        $this->patchSettings(['company_email' => 'no-es-un-correo'])->assertUnprocessable()->assertJsonValidationErrors('company_email');
        $this->patchSettings(['reminders_at' => '25:00'])->assertUnprocessable()->assertJsonValidationErrors('reminders_at');
        $this->patchSettings(['invoice_overdue_repeat_days' => 0])->assertUnprocessable()->assertJsonValidationErrors('invoice_overdue_repeat_days');

        $this->assertSame(0, SystemSetting::count());
    }

    public function test_only_the_administrator_can_see_or_change_it(): void
    {
        foreach (['recepcionista', 'cajero', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);

            $this->getJson('/api/system-settings/workshop')->assertForbidden();
            $this->patchSettings(['company_name' => 'Otro'])->assertForbidden();
        }

        $this->assertSame(0, SystemSetting::count());
    }

    public function test_changes_are_audited(): void
    {
        $this->actingAsAdmin();

        $this->patchSettings(['default_tax_rate' => 5])->assertOk();

        $this->assertTrue(AuditLog::where('auditable_type', 'system_setting')->exists());
    }

    public function test_the_notification_email_uses_the_saved_sender(): void
    {
        $this->actingAsAdmin();

        $this->patchSettings(['mail_from_name' => 'Taller Central', 'mail_from_address' => 'avisos@mail.com.py'])->assertOk();

        $from = (new ClientNotificationMail(['subject' => 'Aviso', 'greeting' => 'Hola', 'lines' => [], 'rows' => []]))->envelope()->from;

        $this->assertSame('avisos@mail.com.py', $from->address);
        $this->assertSame('Taller Central', $from->name);
    }

    public function test_a_queued_job_sees_the_current_settings_also_after_they_are_removed(): void
    {
        // Cada job prepara su taller en su middleware (`PrepareTenant`, historial 2.96). Un aviso inexistente no envía nada.
        config(['mail.from.name' => 'Remitente del .env']);

        SystemSetting::create(['key' => 'mail.from.name', 'value' => 'Taller Central']);
        SendClientNotification::dispatch(0);
        $this->assertSame('Taller Central', config('mail.from.name'));

        SystemSetting::where('key', 'mail.from.name')->first()->delete();
        SendClientNotification::dispatch(0);
        $this->assertSame('Remitente del .env', config('mail.from.name'));
    }

    public function test_the_reminders_command_uses_the_saved_settings(): void
    {
        SystemSetting::create(['key' => 'notifications.invoice_due_soon_days', 'value' => '9']);

        $this->artisan('notifications:send-reminders')->assertSuccessful();

        $this->assertSame(9, config('notifications.invoice_due_soon_days'));
    }

    public function test_the_reminders_hour_is_the_saved_one_and_counts_once_reached(): void
    {
        // Sin exigir el minuto exacto (T3, paso 5; historial 2.97): el scheduler los despacha en cuanto puede.
        $settings = app(WorkshopSettingService::class);
        config(['notifications.reminders_at' => '08:00']);

        $this->travelTo('2026-11-02 07:59:00');
        $this->assertFalse($settings->remindersTimeReached());

        $this->travelTo('2026-11-02 08:00:00');
        $this->assertTrue($settings->remindersTimeReached());

        $this->travelTo('2026-11-02 09:30:00');
        $this->assertTrue($settings->remindersTimeReached());

        SystemSetting::create(['key' => 'notifications.reminders_at', 'value' => '10:00']);
        $settings->apply();
        $this->assertFalse($settings->remindersTimeReached());
    }
}
