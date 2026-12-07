<?php

namespace Tests\Feature\Claims;

use App\Enums\ClientNotificationType;
use App\Mail\ClientNotificationMail;
use App\Models\Claim;
use App\Models\ClientNotification;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use App\Models\Reception;
use App\Services\ClientNotificationService;
use App\Services\NotificationReminderService;
use Illuminate\Support\Facades\Mail;

/**
 * Avisos de cobro a la aseguradora (M11, reglas 6.39): factura por vencer y vencida, activadas por aseguradora y por
 * tipo, al contacto de Facturación (o al email del cliente empresa); el cliente de una aseguradora no recibe los
 * avisos de cliente.
 */
class InsurerNotificationTest extends ClaimTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    private function reminders(): int
    {
        return app(NotificationReminderService::class)->invoiceReminders();
    }

    private function ofType(ClientNotificationType $type): ClientNotification
    {
        return ClientNotification::where('type', $type)->latest('id')->firstOrFail();
    }

    /**
     * Factura emitida a la aseguradora por el reparto del Ejemplo 1: a crédito, vence en 30 días.
     *
     * @return array{0: Invoice, 1: Insurer, 2: Claim}
     */
    private function insurerInvoice(): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }
        [$workOrder, , $claim] = $this->completedClaimWorkOrder();
        $allocation = $this->postJson($this->url($workOrder))->assertCreated()->json('data');
        $this->postJson($this->url($workOrder, $allocation['id'], 'confirm'))->assertOk();
        $insurer = Insurer::findOrFail($claim->insurer_id);
        $invoice = $this->postJson($this->url($workOrder, $allocation['id'], 'invoices'), ['client_id' => $insurer->client_id])
            ->assertCreated()
            ->json('data');
        $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk();

        return [Invoice::findOrFail($invoice['id']), $insurer, $claim];
    }

    public function test_billing_reminders_go_to_the_billing_contact_once_enabled(): void
    {
        $this->actingAsAdmin();
        [$invoice, $insurer, $claim] = $this->insurerInvoice();
        Mail::fake();

        // Por vencer, con los avisos apagados (así empieza toda aseguradora): queda omitido y no se manda nada.
        $this->travelTo($invoice->due_date->copy()->subDays(2));
        $this->assertSame(1, $this->reminders());
        $this->assertSame(0, $this->reminders());
        $skipped = $this->ofType(ClientNotificationType::INSURER_INVOICE_DUE_SOON);
        $this->assertSame('skipped', $skipped->status->value);
        $this->assertSame('La aseguradora no tiene activado este aviso.', $skipped->error);
        // El aviso de cliente no se registra para la factura de la aseguradora.
        $this->assertSame(0, ClientNotification::where('type', ClientNotificationType::INVOICE_DUE_SOON)->count());
        Mail::assertNothingSent();

        // Contacto principal de Siniestros y uno de Facturación: el aviso va al de Facturación.
        $this->postJson("/api/insurers/{$insurer->id}/contacts", ['name' => 'Laura Benítez', 'role' => 'claims', 'email' => 'siniestros@example.com', 'is_primary' => true])->assertCreated();
        $this->postJson("/api/insurers/{$insurer->id}/contacts", ['name' => 'Pedro Ortiz', 'role' => 'billing', 'email' => 'cobros@example.com'])->assertCreated();
        $this->patchJson("/api/insurers/{$insurer->id}", ['notify_invoice_due_soon' => true, 'notify_invoice_overdue' => true])
            ->assertOk()
            ->assertJsonPath('data.notify_invoice_due_soon', true)
            ->assertJsonPath('data.notify_invoice_overdue', true)
            ->assertJsonPath('data.billing_recipient', ['name' => 'Pedro Ortiz', 'email' => 'cobros@example.com', 'source' => 'contact']);

        // Vencida hace un día: se manda; hasta cumplir 7 días no se repite.
        $this->travel(3)->days();
        $this->assertSame(1, $this->reminders());
        $this->assertSame(0, $this->reminders());
        $sent = $this->ofType(ClientNotificationType::INSURER_INVOICE_OVERDUE);
        $this->assertSame('sent', $sent->status->value);
        $this->assertSame('cobros@example.com', $sent->recipient);
        $this->assertSame($insurer->client_id, $sent->client_id);
        Mail::assertSent(ClientNotificationMail::class, fn (ClientNotificationMail $mail) => $mail->hasTo('cobros@example.com'));
        $this->assertSame(0, ClientNotification::where('type', ClientNotificationType::INVOICE_OVERDUE)->count());

        $content = app(ClientNotificationService::class)->content($sent);
        $this->assertSame('Estimados, Seguros del Sur S.A.', $content['greeting']);
        $this->assertSame("Factura {$invoice->number} vencida (siniestro {$claim->claim_number})", $content['subject']);
        $plate = Reception::findOrFail($claim->reception_id)->vehicle->plate;
        $this->assertStringContainsString("Siniestro {$claim->claim_number}", $content['lines'][1]);
        $this->assertStringContainsString($plate, $content['lines'][1]);
        $this->assertStringContainsString("asegurado {$claim->insured_name}", $content['lines'][1]);

        // El reenvío va al destinatario actual; con la aseguradora inactiva se rechaza.
        $this->postJson("/api/client-notifications/{$sent->id}/resend")->assertCreated()->assertJsonPath('data.status.value', 'sent');
        $this->postJson("/api/insurers/{$insurer->id}/deactivate")->assertOk();
        $this->postJson("/api/client-notifications/{$sent->id}/resend")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INSURER_NOTIFICATIONS_DISABLED')
            ->assertJsonPath('message', 'La aseguradora está inactiva.');

        // Inactiva, el aviso del período siguiente queda omitido.
        $this->travel(7)->days();
        $this->assertSame(1, $this->reminders());
        $this->assertSame('La aseguradora está inactiva.', $this->ofType(ClientNotificationType::INSURER_INVOICE_OVERDUE)->error);
    }

    public function test_without_a_billing_contact_the_company_email_is_used(): void
    {
        $this->actingAsAdmin();
        [$invoice, $insurer] = $this->insurerInvoice();
        $insurer->update(['notify_invoice_due_soon' => true]);
        $email = $insurer->client->email;
        // Un contacto que no es de Facturación no cuenta.
        $this->postJson("/api/insurers/{$insurer->id}/contacts", ['name' => 'Laura Benítez', 'role' => 'claims', 'email' => 'siniestros@example.com'])->assertCreated();
        $this->getJson("/api/insurers/{$insurer->id}")
            ->assertOk()
            ->assertJsonPath('data.billing_recipient.email', $email)
            ->assertJsonPath('data.billing_recipient.source', 'client');
        Mail::fake();

        $this->travelTo($invoice->due_date->copy()->subDay());
        $this->assertSame(1, $this->reminders());
        $notification = $this->ofType(ClientNotificationType::INSURER_INVOICE_DUE_SOON);
        $this->assertSame('sent', $notification->status->value);
        $this->assertSame($email, $notification->recipient);
        Mail::assertSent(ClientNotificationMail::class, fn (ClientNotificationMail $mail) => $mail->hasTo($email));
    }

    public function test_the_insurer_client_does_not_get_client_notices(): void
    {
        $this->actingAsAdmin();
        $insurer = Insurer::findOrFail($this->insurer());
        $client = $insurer->client;
        // Aunque tenga los avisos de cliente activos (p. ej. un cliente existente vinculado).
        $client->update(['notifications_enabled' => true]);
        $this->getJson("/api/clients/{$client->id}")->assertOk()->assertJsonPath('data.insurer', ['id' => $insurer->id, 'code' => $insurer->code]);
        $reception = Reception::create(['client_id' => $client->id, 'vehicle_id' => $this->openReception()->vehicle_id, 'reception_date' => now()->toDateString()]);
        $service = app(ClientNotificationService::class);
        Mail::fake();

        $notice = $service->notify(ClientNotificationType::VEHICLE_READY, $reception, $client);
        $this->assertSame('skipped', $notice->status->value);
        $this->assertSame(ClientNotificationService::INSURER_CLIENT_SKIP, $notice->error);
        $this->postJson("/api/client-notifications/{$notice->id}/resend")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INSURER_NOTIFICATIONS_DISABLED');
        Mail::assertNothingSent();

        // Eliminada la aseguradora (sin siniestros), el cliente vuelve a recibir sus avisos.
        $this->deleteJson("/api/insurers/{$insurer->id}")->assertOk();
        $this->getJson("/api/clients/{$client->id}")->assertOk()->assertJsonPath('data.insurer', null);
        $this->assertSame('sent', $service->notify(ClientNotificationType::VEHICLE_READY, $reception, $client)->refresh()->status->value);
    }

    public function test_only_who_edits_insurers_turns_the_notices_on(): void
    {
        $this->actingAsAdmin();
        $id = $this->insurer();

        $this->patchJson("/api/insurers/{$id}", ['notify_invoice_overdue' => 'sí'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['notify_invoice_overdue']);

        $this->actingAsRole('cajero');
        $this->patchJson("/api/insurers/{$id}", ['notify_invoice_overdue' => true])->assertForbidden();
        $this->getJson("/api/insurers/{$id}")->assertOk()->assertJsonPath('data.notify_invoice_overdue', false);

        $this->actingAsRole('recepcionista');
        $this->patchJson("/api/insurers/{$id}", ['notify_invoice_overdue' => true])
            ->assertOk()
            ->assertJsonPath('data.notify_invoice_overdue', true)
            ->assertJsonPath('data.notify_invoice_due_soon', false);
    }
}
