<?php

namespace Tests\Feature\Collections;

use App\Enums\InternalNotificationType;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\CollectionAction;
use App\Models\InvoiceStamp;
use App\Services\CollectionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Claims\ClaimTestCase;

/**
 * Gestiones de cobranza (COB-06, docs/diseno-cob-cobranza.md, reglas 7 a 18): validación de la promesa y la factura,
 * estado derivado de la promesa, seguimiento (cierre al registrar otra gestión, edición limitada), recordatorio al
 * responsable, agenda, baja del cliente bloqueada y permisos.
 */
class CollectionActionTest extends ClaimTestCase
{
    /**
     * Factura emitida del cliente indicado (o del suyo), a crédito.
     */
    private function issuedFor(?int $clientId = null): array
    {
        if (! InvoiceStamp::exists()) {
            $this->createStamp()->assertCreated();
        }

        $invoice = $this->readyInvoice();

        if ($clientId !== null) {
            DB::table('invoices')->where('id', $invoice['id'])->update(['client_id' => $clientId]);
        }

        $this->patchJson("/api/invoices/{$invoice['id']}", ['condition' => 'credit', 'due_date' => now()->addDays(30)->toDateString()])->assertOk();

        return $this->postJson("/api/invoices/{$invoice['id']}/issue")->assertOk()->json('data');
    }

    private function pay(array $invoice, int $amount): array
    {
        return $this->postJson("/api/invoices/{$invoice['id']}/payments", ['amount' => $amount, 'method' => 'transfer', 'reference' => 'TR-'.random_int(1000, 9999)])->assertCreated()->json('data');
    }

    private function register(array $data): TestResponse
    {
        return $this->postJson('/api/collection-actions', [
            'channel' => 'phone',
            'result' => 'contacted',
            ...$data,
        ]);
    }

    private function promise(int $clientId, int $amount, string $date, array $extra = []): array
    {
        return $this->register([
            'client_id' => $clientId,
            'result' => 'promise',
            'promised_amount' => $amount,
            'promised_date' => $date,
            ...$extra,
        ])->assertCreated()->json('data');
    }

    public function test_the_promise_and_the_invoice_are_validated(): void
    {
        $this->actingAsAdmin();
        $invoice = $this->issuedFor();
        $clientId = $invoice['client_id'];
        $other = $this->issuedFor();
        $receptionist = $this->actingAsRole('recepcionista');
        $this->actingAsAdmin();

        $this->register(['client_id' => $clientId, 'result' => 'promise'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'VALIDATION_ERROR')
            ->assertJsonPath('errors.promised_amount.0', 'El importe prometido es obligatorio con una promesa de pago.')
            ->assertJsonPath('errors.promised_date.0', 'La fecha prometida es obligatoria con una promesa de pago.');
        $this->register(['client_id' => $clientId, 'promised_amount' => 1000, 'promised_date' => now()->toDateString()])
            ->assertStatus(422)
            ->assertJsonPath('errors.promised_amount.0', 'El importe prometido solo va con una promesa de pago.')
            ->assertJsonPath('errors.promised_date.0', 'La fecha prometida solo va con una promesa de pago.');
        $this->register(['client_id' => $clientId, 'result' => 'promise', 'promised_amount' => 1500.5, 'promised_date' => now()->subDay()->toDateString()])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['promised_amount']);
        $this->register(['client_id' => $clientId, 'result' => 'promise', 'promised_amount' => 1500, 'promised_date' => now()->subDay()->toDateString()])
            ->assertStatus(422)
            ->assertJsonPath('errors.promised_date.0', 'La fecha prometida no puede ser anterior al contacto.');

        // Factura de otro cliente, o en borrador.
        $this->register(['client_id' => $clientId, 'invoice_id' => $other['id']])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice_id.0', 'La factura debe ser una factura emitida del mismo cliente.');
        $draft = $this->readyInvoice();
        DB::table('invoices')->where('id', $draft['id'])->update(['client_id' => $clientId]);
        $this->register(['client_id' => $clientId, 'invoice_id' => $draft['id']])->assertStatus(422)->assertJsonValidationErrors(['invoice_id']);

        // Contacto futuro, próximo contacto pasado, responsable sin permiso y canal desconocido.
        $this->register(['client_id' => $clientId, 'contacted_at' => now()->addHour()->toDateTimeString()])->assertStatus(422)->assertJsonValidationErrors(['contacted_at']);
        $this->register(['client_id' => $clientId, 'next_contact_date' => now()->subDay()->toDateString()])->assertStatus(422)->assertJsonValidationErrors(['next_contact_date']);
        $this->register(['client_id' => $clientId, 'next_contact_date' => now()->toDateString(), 'assigned_to' => $receptionist->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.assigned_to.0', 'El responsable debe ser un usuario activo que pueda registrar gestiones de cobranza.');
        $this->register(['client_id' => $clientId, 'channel' => 'fax'])->assertStatus(422)->assertJsonValidationErrors(['channel']);
        $this->register(['client_id' => 999999])->assertStatus(422)->assertJsonValidationErrors(['client_id']);

        $this->assertSame(0, CollectionAction::count());
    }

    public function test_a_new_action_closes_the_pending_follow_ups_of_the_client(): void
    {
        $this->actingAsAdmin();
        $invoice = $this->issuedFor();
        $clientId = $invoice['client_id'];
        $otherClient = $this->issuedFor()['client_id'];
        $cashier = $this->actingAsRole('cajero');
        $admin = $this->actingAsAdmin();

        $first = $this->register([
            'client_id' => $clientId,
            'invoice_id' => $invoice['id'],
            'channel' => 'whatsapp',
            'result' => 'no_answer',
            'contact_name' => 'Ana',
            'next_contact_date' => now()->addDays(2)->toDateString(),
            'assigned_to' => $cashier->id,
        ])
            ->assertCreated()
            ->assertJsonPath('message', 'Gestión de cobranza registrada correctamente.')
            ->assertJsonPath('data.client.id', $clientId)
            ->assertJsonPath('data.invoice.number', $invoice['number'])
            ->assertJsonPath('data.channel.label', 'WhatsApp')
            ->assertJsonPath('data.result.label', 'No contesta')
            ->assertJsonPath('data.promise_status', null)
            ->assertJsonPath('data.follow_up_status.value', 'pending')
            ->assertJsonPath('data.assigned_to.id', $cashier->id)
            ->json('data');
        $otherPending = $this->register(['client_id' => $otherClient, 'next_contact_date' => now()->toDateString()])->assertCreated()->json('data');

        // Sin responsable, quien registra; sin próximo contacto, sin seguimiento.
        $this->assertSame($admin->id, $otherPending['assigned_to']['id']);
        $this->register(['client_id' => $otherClient, 'assigned_to' => $cashier->id])
            ->assertCreated()
            ->assertJsonPath('data.follow_up_status', null)
            ->assertJsonPath('data.assigned_to', null);
        $this->assertSame('done', CollectionAction::findOrFail($otherPending['id'])->follow_up_status->value);

        // La gestión siguiente del cliente cierra la anterior; las de otro cliente no cambian.
        $otherAgain = $this->register(['client_id' => $otherClient, 'next_contact_date' => now()->toDateString()])->assertCreated()->json('data');
        $this->register(['client_id' => $clientId, 'result' => 'contacted'])->assertCreated();

        $closed = CollectionAction::findOrFail($first['id']);
        $this->assertSame('done', $closed->follow_up_status->value);
        $this->assertSame($admin->id, $closed->follow_up_done_by);
        $this->assertNotNull($closed->follow_up_done_at);
        $this->assertSame('pending', CollectionAction::findOrFail($otherAgain['id'])->follow_up_status->value);
    }

    public function test_the_promise_status_is_derived_from_payments_and_withholdings_in_its_window(): void
    {
        $this->actingAsAdmin();
        $invoice = $this->issuedFor();
        $clientId = $invoice['client_id'];
        $second = $this->issuedFor($clientId);

        // Promesa por la deuda total: cuentan los pagos de cualquier factura del cliente.
        $general = $this->promise($clientId, 100000, now()->addDays(5)->toDateString());
        // Promesa por una factura: solo cuentan los de esa factura.
        $byInvoice = $this->promise($clientId, 60000, now()->addDays(5)->toDateString(), ['invoice_id' => $invoice['id']]);
        $this->assertSame('pending', $general['promise_status']['value']);
        $this->assertSame('0.00', $general['promise_paid']);

        $this->pay($second, 50000);
        $cancelled = $this->pay($invoice, 40000);
        $this->postJson("/api/payments/{$cancelled['id']}/cancel", ['reason' => 'Cargado dos veces'])->assertOk();
        $this->getJson("/api/collection-actions/{$general['id']}")
            ->assertOk()
            ->assertJsonPath('data.promise_paid', '50000.00')
            ->assertJsonPath('data.promise_status.value', 'pending');
        $this->getJson("/api/collection-actions/{$byInvoice['id']}")->assertJsonPath('data.promise_paid', '0.00');

        // Un pago y una retención de la factura completan las dos promesas, antes de la fecha.
        $this->pay($invoice, 45000);
        $this->postJson("/api/invoices/{$invoice['id']}/withholdings", [
            'tax' => 'vat',
            'amount' => 15000,
            'certificate_number' => '001-001-'.random_int(1000000, 9999999),
            'certificate_stamp_number' => '17654321',
            'withholding_date' => now()->toDateString(),
        ])->assertCreated();
        $this->getJson("/api/collection-actions/{$general['id']}")
            ->assertJsonPath('data.promise_paid', '110000.00')
            ->assertJsonPath('data.promise_status.label', 'Cumplida');
        $this->getJson("/api/collection-actions/{$byInvoice['id']}")->assertJsonPath('data.promise_status.value', 'kept');

        // Vencida sin llegar al importe: incumplida. Un pago anterior al contacto no cuenta.
        $broken = $this->promise($clientId, 500000, now()->toDateString());
        DB::table('collection_actions')->where('id', $broken['id'])->update([
            'contacted_at' => now()->subDays(10),
            'promised_date' => now()->subDays(3)->toDateString(),
        ]);
        DB::table('payments')->where('invoice_id', $second['id'])->update(['payment_date' => now()->subDays(12)->toDateString()]);
        $this->getJson("/api/collection-actions/{$broken['id']}")
            ->assertJsonPath('data.promise_status.value', 'broken')
            ->assertJsonPath('data.promise_paid', '0.00');

        // El filtro usa el mismo cálculo.
        $ids = fn (string $status) => collect($this->getJson("/api/collection-actions?promise_status={$status}")->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$byInvoice['id']], $ids('kept'));
        $this->assertSame([$broken['id']], $ids('broken'));
        $this->assertSame([$general['id']], $ids('pending'));
    }

    public function test_only_the_follow_up_fields_can_be_edited(): void
    {
        $this->actingAsAdmin();
        $clientId = $this->issuedFor()['client_id'];
        $cashier = $this->actingAsRole('cajero');
        $admin = $this->actingAsAdmin();
        $action = $this->promise($clientId, 10000, now()->addDay()->toDateString(), ['notes' => 'Llamar a la tarde']);

        $this->patchJson("/api/collection-actions/{$action['id']}", ['result' => 'dispute', 'promised_amount' => 1, 'channel' => 'email'])
            ->assertStatus(422)
            ->assertJsonPath('errors.result.0', 'Lo registrado en el contacto no se modifica: si fue un error, registre otra gestión.')
            ->assertJsonValidationErrors(['promised_amount', 'channel']);
        $this->patchJson("/api/collection-actions/{$action['id']}", ['assigned_to' => $cashier->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.assigned_to.0', 'Sin próximo contacto no hay responsable del seguimiento.');
        $this->patchJson("/api/collection-actions/{$action['id']}", ['follow_up_done' => true])
            ->assertStatus(422)
            ->assertJsonPath('errors.follow_up_done.0', 'La gestión no tiene un seguimiento pendiente.');

        // Notas, contacto y seguimiento con responsable.
        $this->patchJson("/api/collection-actions/{$action['id']}", [
            'notes' => 'Pidió que lo llamen el lunes',
            'contact_name' => 'Juan',
            'next_contact_date' => now()->addDays(3)->toDateString(),
            'assigned_to' => $cashier->id,
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Gestión de cobranza actualizada correctamente.')
            ->assertJsonPath('data.notes', 'Pidió que lo llamen el lunes')
            ->assertJsonPath('data.follow_up_status.value', 'pending')
            ->assertJsonPath('data.assigned_to.id', $cashier->id)
            ->assertJsonPath('data.result.value', 'promise')
            ->assertJsonPath('data.promised_amount', '10000.00');

        // Sin próximo contacto se quita el seguimiento; con otra fecha vuelve, y se marca hecho.
        $this->patchJson("/api/collection-actions/{$action['id']}", ['next_contact_date' => null])
            ->assertOk()
            ->assertJsonPath('data.follow_up_status', null)
            ->assertJsonPath('data.assigned_to', null);
        $this->patchJson("/api/collection-actions/{$action['id']}", ['next_contact_date' => now()->toDateString()])
            ->assertOk()
            ->assertJsonPath('data.assigned_to.id', $admin->id);
        $this->patchJson("/api/collection-actions/{$action['id']}", ['follow_up_done' => true])
            ->assertOk()
            ->assertJsonPath('data.follow_up_status.label', 'Hecho')
            ->assertJsonPath('data.follow_up_done_by.id', $admin->id);

        // Hecho no vuelve a pendiente ni cambia de fecha o responsable; las notas sí se editan.
        $this->patchJson("/api/collection-actions/{$action['id']}", ['next_contact_date' => now()->addDays(4)->toDateString()])
            ->assertStatus(422)
            ->assertJsonPath('errors.next_contact_date.0', 'El seguimiento ya está hecho: registre otra gestión para seguir el caso.');
        $this->patchJson("/api/collection-actions/{$action['id']}", ['notes' => null])->assertOk()->assertJsonPath('data.notes', null);

        // Cada cambio queda en la auditoría.
        $this->assertGreaterThanOrEqual(6, AuditLog::where('auditable_type', 'collection_action')->where('auditable_id', $action['id'])->count());
    }

    public function test_the_follow_up_reminder_goes_once_to_the_assignee(): void
    {
        $this->actingAsAdmin();
        $invoice = $this->issuedFor();
        $clientId = $invoice['client_id'];
        $cashier = $this->actingAsRole('cajero');
        $creator = $this->actingAsAdmin();

        $today = $this->register(['client_id' => $clientId, 'next_contact_date' => now()->toDateString(), 'assigned_to' => $cashier->id])->assertCreated()->json('data');
        $otherClient = $this->issuedFor()['client_id'];
        $later = $this->register(['client_id' => $otherClient, 'next_contact_date' => now()->addDays(2)->toDateString()])->assertCreated()->json('data');
        $service = app(CollectionService::class);

        $this->assertSame(1, $service->followUpReminders());
        $this->assertSame(0, $service->followUpReminders(), 'Una sola vez por gestión');

        $notification = $cashier->fresh()->notifications()->where('type', InternalNotificationType::COLLECTION_FOLLOW_UP->value)->sole();
        $this->assertSame(InternalNotificationType::COLLECTION_FOLLOW_UP->value, $notification->type);
        $this->assertSame(['type' => 'client', 'id' => $clientId, 'code' => null], $notification->data['subject']);
        $this->assertStringContainsString(Client::findOrFail($clientId)->display_name, $notification->data['message']);
        $this->assertStringContainsString('Saldo a hoy: Gs. '.number_format((float) $invoice['totals']['total'], 0, ',', '.'), $notification->data['message']);
        $this->assertSame(0, $creator->fresh()->notifications()->where('type', InternalNotificationType::COLLECTION_FOLLOW_UP->value)->count());

        // Llega la fecha de la otra (va a quien la registró) y una fecha nueva vuelve a avisar.
        $this->travel(2)->days();
        $this->assertSame(1, $service->followUpReminders());
        $this->assertSame(1, $creator->fresh()->notifications()->where('type', InternalNotificationType::COLLECTION_FOLLOW_UP->value)->count());
        $this->patchJson("/api/collection-actions/{$today['id']}", ['next_contact_date' => now()->addDay()->toDateString()])->assertOk();
        $this->travel(1)->days();
        $this->assertSame(1, $service->followUpReminders());
        $this->assertSame(2, $cashier->fresh()->notifications()->where('type', InternalNotificationType::COLLECTION_FOLLOW_UP->value)->count());

        // Hecho: no avisa.
        $this->patchJson("/api/collection-actions/{$later['id']}", ['follow_up_done' => true])->assertOk();
        DB::table('collection_actions')->update(['reminded_at' => null]);
        $this->assertSame(1, $service->followUpReminders());
    }

    public function test_the_agenda_lists_pending_follow_ups_until_a_date(): void
    {
        $this->actingAsAdmin();
        $first = $this->issuedFor()['client_id'];
        $second = $this->issuedFor()['client_id'];
        $third = $this->issuedFor()['client_id'];
        $cashier = $this->actingAsRole('cajero');
        $this->actingAsAdmin();

        $soon = $this->register(['client_id' => $first, 'next_contact_date' => now()->addDay()->toDateString(), 'assigned_to' => $cashier->id])->json('data');
        $today = $this->register(['client_id' => $second, 'next_contact_date' => now()->toDateString()])->json('data');
        $this->register(['client_id' => $third, 'next_contact_date' => now()->addDays(5)->toDateString()]);

        $agenda = fn (string $query) => collect($this->getJson("/api/collection-actions?{$query}")->assertOk()->json('data'))->pluck('id')->all();
        $until = now()->addDay()->toDateString();

        $this->assertSame([$today['id'], $soon['id']], $agenda("follow_up_until={$until}"));
        $this->assertSame([$soon['id']], $agenda("follow_up_until={$until}&assigned_to={$cashier->id}"));
        $this->assertSame([$today['id']], $agenda("client_id={$second}"));
        $this->getJson('/api/collection-actions?promise_status=lost')->assertStatus(422)->assertJsonValidationErrors(['promise_status']);
    }

    public function test_a_client_with_collection_actions_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();
        $client = Client::create(['document_number' => 'QA-COB-06', 'first_name' => 'Sin', 'last_name' => 'Facturas', 'phone' => '0981000000', 'email' => 'qa-cob06@example.com']);
        $this->register(['client_id' => $client->id, 'result' => 'wrong_contact'])->assertCreated();

        $this->deleteJson("/api/clients/{$client->id}")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'CLIENT_IN_USE')
            ->assertJsonPath('message', 'El cliente tiene vehículos, recepciones, facturas o gestiones de cobranza y no puede eliminarse.');
    }

    public function test_only_the_administrator_and_the_cashier_manage_collection_actions(): void
    {
        $client = Client::create(['document_number' => 'QA-COB-06-B', 'first_name' => 'Con', 'last_name' => 'Permiso', 'phone' => '0981000000', 'email' => 'qa-cob06b@example.com']);

        $receptionist = $this->actingAsRole('recepcionista');
        $admin = $this->actingAsAdmin();
        $cashier = $this->actingAsRole('cajero');
        $action = $this->register(['client_id' => $client->id, 'next_contact_date' => now()->toDateString()])->assertCreated()->json('data');

        // Responsables posibles: quienes pueden registrar gestiones, sin la recepcionista.
        $assignees = collect($this->getJson('/api/collection-actions/assignees')->assertOk()->json('data'));
        $this->assertTrue($assignees->contains(fn (array $user) => $user['id'] === $cashier->id && $user['name'] === 'Test Cajero'));
        $this->assertTrue($assignees->contains('id', $admin->id));
        $this->assertFalse($assignees->contains('id', $receptionist->id));

        $this->getJson('/api/collection-actions')->assertOk();
        $this->getJson("/api/collection-actions/{$action['id']}")->assertOk();
        $this->patchJson("/api/collection-actions/{$action['id']}", ['notes' => 'Ok'])->assertOk();
        $this->deleteJson("/api/collection-actions/{$action['id']}")->assertStatus(405);

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/collection-actions')->assertForbidden()->assertJsonPath('error_code', 'FORBIDDEN');
            $this->getJson('/api/collection-actions/assignees')->assertForbidden();
            $this->register(['client_id' => $client->id])->assertForbidden();
            $this->patchJson("/api/collection-actions/{$action['id']}", ['notes' => 'No'])->assertForbidden();
        }
    }

    /**
     * La migración da los permisos a los roles de un taller ya creado, según la matriz; se revierte y repetirla no
     * duplica nada.
     */
    public function test_the_permission_migration_applies_to_existing_workshops(): void
    {
        $migration = require database_path('migrations/0001_01_01_000097_add_collection_action_permissions.php');
        $all = ['collection-actions.index', 'collection-actions.store', 'collection-actions.update'];
        $role = fn (string $name) => Role::findByName($name, 'api')->fresh()->permissions->pluck('name')->intersect($all)->values()->all();

        $migration->down();
        $this->assertSame(0, Permission::whereIn('name', $all)->count());

        $migration->up();
        $migration->up();

        $this->assertSame(3, Permission::whereIn('name', $all)->count());
        $this->assertEqualsCanonicalizing($all, $role('administrador'));
        $this->assertEqualsCanonicalizing($all, $role('cajero'));

        foreach (['recepcionista', 'jefe-taller', 'deposito', 'mechanic'] as $name) {
            $this->assertSame([], $role($name), $name);
        }
    }
}
