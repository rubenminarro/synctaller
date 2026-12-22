<?php

/**
 * Prueba manual de concurrencia de facturación y cobros (INT-05, línea FCS), contra MySQL. SQLite no reproduce el
 * bloqueo de filas, por eso no está en la suite. Extiende `document_sequence_concurrency.php` a los flujos de dinero.
 *
 *   php tests/Manual/billing_concurrency.php <base del taller> [escenario|todos] [procesos] [rondas]
 *
 * Escenarios: emision, pagos, recibos, responsable, reparto, apertura y cierre (estos dos de caja, COB-02 a COB-04),
 * nota y deducible (SIN-05), acreditacion (CON-02a), liquidacion (CON-02b), lote (CON-03), conciliacion (CON-04) y saldo (COB-07). Cada ronda arma sus datos, lanza N
 * procesos que arrancan en el mismo instante y verifica el resultado en la base. Una excepción sin `error_code` de negocio (un 500 para el
 * usuario, incluido un deadlock) o un código no previsto es una falla. Después de cada ronda corre las invariantes del
 * reparto (`AllocationIntegrityService`, SIN-05): un hallazgo también es una falla. Sale con 0 si todo pasa.
 *
 * Escribe en la base: solo corre sobre un taller de demostración (`is_demo`) con base propia, nunca sobre `synctaller`.
 * Preparación, en un MySQL descartable (los comandos de la CI, job `backend-mysql`):
 *
 *   php artisan migrate --force --database=central --path=database/migrations/central
 *   php artisan tenants:create "INT-05" int05.<TENANT_BASE_DOMAIN> synctaller_int05 --demo --no-interaction \
 *       --admin-email=… --admin-username=… --admin-first-name=… --admin-last-name=… \
 *       --company-name=… --company-legal-name=… --company-tax-id=…
 *   php tests/Manual/billing_concurrency.php synctaller_int05
 *
 * Usa los datos de la demo: el timbrado vigente, una factura emitida como molde de los borradores y el reparto de C05
 * (OT con reparto confirmado, dos responsables y siniestro abierto). Con MAIL_MAILER=array y QUEUE_CONNECTION=sync no
 * sale ningún email.
 */

use App\Enums\AllocationStatus;
use App\Enums\BudgetItemResponsibility;
use App\Enums\BudgetItemType;
use App\Enums\BudgetStatus;
use App\Enums\InsurerAuthorizationDecision;
use App\Enums\InvoiceCondition;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\AppException;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\Budget;
use App\Models\CardProcessor;
use App\Models\CardSettlement;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Claim;
use App\Models\ClientCredit;
use App\Models\ClientRefund;
use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Models\InvoiceItem;
use App\Models\InvoiceStamp;
use App\Models\Mechanic;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\PaymentSettlement;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderAllocation;
use App\Models\WorkOrderPart;
use App\Multitenancy\TenantRuntime;
use App\Services\AdvanceInvoiceService;
use App\Services\AllocationBillingService;
use App\Services\AllocationIntegrityService;
use App\Services\AllocationService;
use App\Services\BankReconciliationService;
use App\Services\BudgetService;
use App\Services\CardSettlementService;
use App\Services\CashSessionService;
use App\Services\ClaimService;
use App\Services\ClientCreditService;
use App\Services\CreditNoteService;
use App\Services\InsurerAuthorizationService;
use App\Services\InvoiceService;
use App\Services\InvoiceWithholdingService;
use App\Services\OwnerShareService;
use App\Services\PaymentBatchService;
use App\Services\PaymentService;
use App\Services\PaymentSettlementService;
use App\Services\WorkOrderPartService;
use App\Services\WorkOrderService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const CASHIER = 'caja1@mail.com.py';
const ADMIN = 'admin@mail.com.py';
const SCENARIOS = ['emision', 'pagos', 'recibos', 'responsable', 'reparto', 'apertura', 'cierre', 'nota', 'deducible', 'acreditacion', 'liquidacion', 'lote', 'conciliacion', 'saldo', 'anticipo'];

/**
 * Activa el taller de la base indicada. Solo uno de demostración: el script escribe y anula documentos.
 */
function activateTenant(string $database): Tenant
{
    if (DB::connection()->getDriverName() !== 'mysql') {
        fail('Esta prueba es para MySQL (conexión actual: '.DB::connection()->getDriverName().').');
    }

    if ($database === 'synctaller' || $database === config('database.connections.central.database')) {
        fail("La base «{$database}» no se usa en esta prueba: crear un taller de demostración propio.");
    }

    $tenant = Tenant::where('database', $database)->first() ?? fail("Ningún taller registrado usa la base «{$database}».");

    if (! $tenant->is_demo) {
        fail("El taller #{$tenant->id} no es de demostración: la prueba escribe y anula documentos.");
    }

    $tenant->makeCurrent();
    app(TenantRuntime::class)->ensureReady();

    return $tenant;
}

function fail(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

function user(string $email): User
{
    return User::where('email', $email)->first() ?? fail("Falta el usuario {$email} de la demo.");
}

/**
 * Cierra la sesión con lo que haya: la justificación va siempre, así una diferencia no la rechaza. Con la política de
 * SEG-04 del cierre con diferencia activa la prueba no sirve.
 */
function closeSession(CashSession $session, User $user): int
{
    $result = app(CashSessionService::class)->close($session, ['counted_cash' => 0, 'difference_reason' => 'Prueba de concurrencia (COB-04)'], $user);

    return $result instanceof CashSession ? $result->id : fail('El cierre quedó pendiente de aprobación (SEG-04): la prueba necesita la política «none».');
}

function cancelCreditNote(InvoiceCreditNote $creditNote, User $user): int
{
    $result = app(CreditNoteService::class)->cancel($creditNote, 'Prueba de concurrencia (SIN-05)', $user);

    return $result instanceof InvoiceCreditNote ? $result->id : fail('La anulación quedó pendiente de aprobación (SEG-04): la prueba necesita la política «none».');
}

function cancelPayment(Payment $payment, User $user): int
{
    $result = app(PaymentService::class)->cancel($payment, 'Prueba de concurrencia (CON-02a)', $user);

    return $result instanceof Payment ? $result->id : fail('La anulación quedó pendiente de aprobación (SEG-04): la prueba necesita la política «none».');
}

/**
 * Liquidación de tarjeta sin comisión ni retenciones (CON-02b): lo acreditado es la suma de los cobros, sin diferencia.
 */
function registerCardSettlement(array $op, User $user): int
{
    $result = app(CardSettlementService::class)->register([
        'card_processor_id' => $op['processor'],
        'bank_account_id' => $op['account'],
        'document_number' => $op['number'],
        'stamp_number' => '16543210',
        'document_date' => now()->toDateString(),
        'credited_on' => now()->toDateString(),
        'commission_vat_amount' => 0,
        'credited_amount' => $op['amount'],
        'lines' => array_map(fn (int $payment) => ['payment_id' => $payment, 'commission_amount' => 0], $op['payments']),
    ], $user);

    return $result instanceof CardSettlement ? $result->id : fail('La liquidación quedó pendiente de aprobación (SEG-04): la prueba no tiene diferencias.');
}

/**
 * Devolución por transferencia (COB-07): con la política de SEG-04 activa quedaría pendiente y la prueba no sirve.
 */
function cancelInvoice(Invoice $invoice, User $user): int
{
    $result = app(InvoiceService::class)->cancel($invoice, 'Prueba de concurrencia (COB-08)', $user);

    return $result instanceof Invoice ? $result->id : fail('La anulación quedó pendiente de aprobación (SEG-04): la prueba necesita la política «none».');
}

function advanceCreditNote(array $op, User $user): int
{
    $invoice = Invoice::findOrFail($op['invoice']);

    return app(CreditNoteService::class)->register($invoice, [
        'number' => $op['number'],
        'stamp_number' => '12345678',
        'issue_date' => now()->toDateString(),
        'reason' => 'Prueba de concurrencia (COB-08)',
        'reason_code' => 'discount',
        'items' => [['invoice_item_id' => $invoice->items()->firstOrFail()->id, 'amount' => $op['amount']]],
    ], $user)->id;
}

function refundCredit(array $op, User $user): string
{
    $result = app(ClientCreditService::class)->refund(ClientCredit::findOrFail($op['credit']), [
        'amount' => $op['amount'],
        'method' => PaymentMethod::TRANSFER->value,
        'bank_account_id' => $op['account'],
        'reference' => 'COB-07',
        'reason' => 'Prueba de concurrencia (COB-07)',
    ], $user);

    return $result instanceof ClientRefund ? $result->code : fail('La devolución quedó pendiente de aprobación (SEG-04): la prueba necesita la política «none».');
}

// ---------------------------------------------------------------------------------------------------------------------
// Proceso hijo: espera el instante de arranque y ejecuta sus operaciones en orden; una línea JSON por operación.
// ---------------------------------------------------------------------------------------------------------------------

if (($argv[1] ?? null) === '--child') {
    activateTenant($argv[2]);
    $startAt = (float) $argv[3];
    $ops = json_decode(base64_decode($argv[4]), true, flags: JSON_THROW_ON_ERROR);
    $cashier = user(CASHIER);
    $admin = user(ADMIN);
    // Un proceso que llega después del arranque no compite con los demás: la ronda no prueba nada.
    $late = microtime(true) > $startAt;

    while (microtime(true) < $startAt) {
        usleep(500);
    }

    foreach ($ops as $op) {
        $result = ['op' => $op['op'], 'target' => $op['target'], 'late' => $late];
        usleep(($op['delay_ms'] ?? 0) * 1000);

        try {
            $result['ok'] = match ($op['op']) {
                'issue' => app(InvoiceService::class)->issue(Invoice::findOrFail($op['invoice']), $op['stamp'], $cashier)->number,
                'pay' => app(PaymentService::class)->register(Invoice::findOrFail($op['invoice']), [
                    'amount' => $op['amount'],
                    'method' => PaymentMethod::TRANSFER->value,
                    'reference' => 'INT-05',
                    'bank' => 'Banco de prueba',
                ], $cashier)->receipt_number ?? 'sin recibo',
                'bill' => app(InvoiceService::class)->generateForAllocation(WorkOrderAllocation::findOrFail($op['allocation']), $op['client'], $cashier)->id,
                'confirm' => app(AllocationService::class)->confirm(WorkOrderAllocation::findOrFail($op['allocation']), $cashier)->id,
                'open' => app(CashSessionService::class)->open(['cash_register_id' => $op['register'], 'opening_amount' => 0], $cashier)->id,
                'cashpay' => app(PaymentService::class)->register(Invoice::findOrFail($op['invoice']), [
                    'amount' => $op['amount'],
                    'method' => PaymentMethod::CASH->value,
                    'cash_session_id' => $op['session'],
                ], $cashier)->id,
                'close' => closeSession(CashSession::findOrFail($op['session']), $cashier),
                'cancelnote' => cancelCreditNote(InvoiceCreditNote::findOrFail($op['note']), $admin),
                'settle' => app(PaymentSettlementService::class)->confirm(Payment::findOrFail($op['payment']), [
                    'bank_account_id' => $op['account'],
                    'credited_on' => now()->toDateString(),
                    'credited_amount' => $op['amount'],
                ], $cashier)->id,
                'reject' => app(PaymentSettlementService::class)->reject(Payment::findOrFail($op['payment']), 'Prueba de concurrencia (CON-02a)', $cashier)->id,
                'cancelpay' => cancelPayment(Payment::findOrFail($op['payment']), $admin),
                'cardsettle' => registerCardSettlement($op, $cashier),
                'reconmark' => app(BankReconciliationService::class)->mark(BankReconciliation::findOrFail($op['reconciliation']), [
                    ['type' => 'payment_settlement', 'id' => $op['settlement']],
                ], $cashier)->id,
                'reconopen' => app(BankReconciliationService::class)->create([
                    'bank_account_id' => $op['account'],
                    'period_start' => $op['period_start'],
                    'period_end' => $op['period_end'],
                ], $cashier)->id,
                'cancelsettle' => app(PaymentSettlementService::class)->cancel(PaymentSettlement::findOrFail($op['settlement']), 'Prueba de concurrencia (CON-04)', $admin)->id,
                'batch' => app(PaymentBatchService::class)->register([
                    'client_id' => $op['client'],
                    'method' => PaymentMethod::TRANSFER->value,
                    'batch_date' => now()->toDateString(),
                    'reference' => $op['reference'],
                    'transfer_amount' => array_sum(array_column($op['lines'], 'amount')),
                    'payments' => $op['lines'],
                    'withholdings' => [],
                ], $cashier)->code,
                'apply' => app(ClientCreditService::class)->apply(ClientCredit::findOrFail($op['credit']), [
                    'invoice_id' => $op['invoice'],
                    'amount' => $op['amount'],
                ], $cashier)->code,
                'refund' => refundCredit($op, $cashier),
                'final' => app(InvoiceService::class)->generate(WorkOrder::findOrFail($op['work_order']), $cashier)->id,
                'creditadv' => advanceCreditNote($op, $admin),
                'canceladv' => cancelInvoice(Invoice::findOrFail($op['invoice']), $admin),
            };
        } catch (AppException $e) {
            $result['code'] = $e->getErrorCode() ?? 'SIN_CODIGO';
            $result['status'] = $e->getStatus();
        } catch (Throwable $e) {
            $result['error'] = get_class($e).': '.Str::limit(strtok($e->getMessage(), "\n"), 300);
        }

        echo json_encode($result, JSON_UNESCAPED_UNICODE), PHP_EOL;
    }

    exit(0);
}

// ---------------------------------------------------------------------------------------------------------------------
// Proceso principal
// ---------------------------------------------------------------------------------------------------------------------

$database = $argv[1] ?? fail('Uso: php tests/Manual/billing_concurrency.php <base del taller> [escenario|todos] [procesos] [rondas]');
$selected = ($argv[2] ?? 'todos') === 'todos' ? SCENARIOS : [$argv[2]];
$processes = max(2, (int) ($argv[3] ?? 8));
$rounds = max(1, (int) ($argv[4] ?? 3));

if (array_diff($selected, SCENARIOS)) {
    fail('Escenario desconocido. Opciones: '.implode(', ', SCENARIOS).' o todos.');
}

$tenant = activateTenant($database);
$cashier = user(CASHIER);
$admin = user(ADMIN);

echo "Taller #{$tenant->id} ({$database}), MySQL ".DB::selectOne('SELECT VERSION() AS v')->v.": {$processes} procesos, {$rounds} rondas".PHP_EOL;

/**
 * Lanza un proceso por lista de operaciones, todos con el mismo instante de arranque, y junta los resultados.
 *
 * @param  list<list<array<string, mixed>>>  $opsPerChild
 * @return list<array<string, mixed>>
 */
function launch(string $database, array $opsPerChild): array
{
    $startAt = microtime(true) + 2.0 + 0.15 * count($opsPerChild);
    $children = [];

    foreach ($opsPerChild as $ops) {
        $stderr = tempnam(sys_get_temp_dir(), 'int05');
        $process = proc_open(
            [PHP_BINARY, __FILE__, '--child', $database, sprintf('%.6F', $startAt), base64_encode(json_encode($ops))],
            [1 => ['pipe', 'w'], 2 => ['file', $stderr, 'w']],
            $pipes
        ) ?: throw new RuntimeException('No se pudo lanzar el proceso.');
        $children[] = [$process, $pipes[1], $stderr, count($ops)];
    }

    $results = [];

    foreach ($children as $i => [$process, $stdout, $stderr, $expected]) {
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', stream_get_contents($stdout)))));
        fclose($stdout);
        proc_close($process);
        $errorOutput = trim((string) file_get_contents($stderr));
        unlink($stderr);

        foreach ($lines as $line) {
            $results[] = ['child' => $i, ...(json_decode($line, true) ?? ['op' => '?', 'target' => '?', 'error' => "Salida ilegible: {$line}"])];
        }

        if (count($lines) !== $expected || $errorOutput !== '') {
            $results[] = ['child' => $i, 'op' => 'proceso', 'target' => '-', 'error' => 'Terminó con '.count($lines)." de {$expected} resultados. ".Str::limit($errorOutput, 500)];
        }
    }

    return $results;
}

/**
 * Clasifica los resultados: ok por destino, códigos permitidos y fallas (errores y códigos no previstos).
 *
 * @param  array<string, list<string>>  $allowed  códigos de negocio admitidos por operación
 * @return array{ok: array<string, int>, codes: array<string, int>, failures: list<string>}
 */
function classify(array $results, array $allowed): array
{
    $summary = ['ok' => [], 'codes' => [], 'failures' => []];

    $late = count(array_unique(array_column(array_filter($results, fn (array $r) => $r['late'] ?? false), 'child')));
    $late === 0 || $summary['failures'][] = "{$late} procesos llegaron después del arranque: no hubo concurrencia real.";

    foreach ($results as $r) {
        $key = "{$r['op']} {$r['target']}";

        if (array_key_exists('ok', $r)) {
            $summary['ok'][$key] = ($summary['ok'][$key] ?? 0) + 1;
        } elseif (isset($r['code']) && in_array($r['code'], $allowed[$r['op']] ?? [], true)) {
            $summary['codes']["{$r['op']} {$r['code']}"] = ($summary['codes']["{$r['op']} {$r['code']}"] ?? 0) + 1;
        } else {
            $summary['failures'][] = "proceso {$r['child']}, {$key}: ".($r['error'] ?? "{$r['status']} {$r['code']} no previsto");
        }
    }

    return $summary;
}

/**
 * Borrador con una línea copiada de una factura emitida de la demo (sin reparto). La numeración no depende del
 * contenido: el molde solo da una línea válida.
 */
function makeDraft(InvoiceCondition $condition, User $user): Invoice
{
    $template = Invoice::whereNull('allocation_id')->where('status', InvoiceStatus::ISSUED)
        ->whereNotNull('customer_tax_id')->has('items')->orderBy('id')->first() ?? fail('La demo no tiene una factura emitida que sirva de molde.');
    $line = $template->items()->orderBy('id')->first();

    $invoice = Invoice::create([
        'work_order_id' => $template->work_order_id,
        'client_id' => $template->client_id,
        'status' => InvoiceStatus::DRAFT,
        'customer_name' => $template->customer_name,
        'customer_tax_id' => $template->customer_tax_id,
        'customer_address' => $template->customer_address,
        'condition' => $condition,
        'due_date' => $condition === InvoiceCondition::CREDIT ? now()->addDays(30)->toDateString() : null,
        'created_by' => $user->id,
    ]);

    $item = new InvoiceItem([
        ...$line->only(['source_type', 'source_id', 'description', 'quantity', 'base_unit_price', 'base_total', 'tax_rate']),
        'discount' => '0',
    ]);
    $item->recalculate();
    $invoice->items()->save($item);

    // Sin cambios: solo recalcula los totales de la factura con el servicio.
    return app(InvoiceService::class)->updateItem($invoice, $item, []);
}

function stampId(): int
{
    $stamps = InvoiceStamp::active()->validOn(now()->startOfDay())->get();

    return $stamps->count() === 1 ? $stamps->first()->id : fail('La prueba necesita exactamente un timbrado activo y vigente.');
}

/**
 * Deja la versión sin facturas vigentes: elimina los borradores y anula las emitidas (antes, sus pagos, notas de
 * crédito y retenciones). Una emitida en otro mes se anula con el reloj en su mes de emisión: es solo preparación.
 */
function clearAllocation(WorkOrderAllocation $allocation, User $admin): void
{
    $invoices = Invoice::where('allocation_id', $allocation->id)->whereIn('status', InvoiceStatus::currentStatuses())->get();

    foreach ($invoices as $invoice) {
        if ($invoice->status === InvoiceStatus::DRAFT) {
            app(InvoiceService::class)->delete($invoice);

            continue;
        }

        $reason = 'Preparación de la prueba de concurrencia (INT-05)';
        $done = fn ($result) => $result instanceof Model && ! $result instanceof OperationApproval
            ? $result
            : fail('Una anulación quedó pendiente de aprobación (SEG-04): la prueba necesita la política «none».');

        foreach ($invoice->withholdings()->registered()->get() as $withholding) {
            $done(app(InvoiceWithholdingService::class)->cancel($withholding, $reason, $admin));
        }

        foreach ($invoice->creditNotes()->registered()->get() as $creditNote) {
            $done(app(CreditNoteService::class)->cancel($creditNote, $reason, $admin));
        }

        foreach ($invoice->payments()->registered()->get() as $payment) {
            $done(app(PaymentService::class)->cancel($payment, $reason, $admin));
        }

        $issued = $invoice->refresh()->issue_date;

        $issued->isSameMonth(now()) ? null : Carbon::setTestNow($issued->copy()->setTime(12, 0));

        try {
            $done(app(InvoiceService::class)->cancel($invoice, $reason, $admin));
        } finally {
            Carbon::setTestNow();
        }
    }
}

/**
 * La OT de la demo con reparto confirmado de dos responsables (C05).
 */
function allocatedWorkOrderId(): int
{
    $allocation = WorkOrderAllocation::where('status', AllocationStatus::CONFIRMED)->get()
        ->first(fn (WorkOrderAllocation $a) => $a->lines()->whereNotNull('client_id')->pluck('client_id')->unique()->count() >= 2);

    return $allocation?->work_order_id ?? fail('La demo no tiene un reparto confirmado con dos responsables.');
}

/**
 * @return list<int>
 */
function responsibleClients(WorkOrderAllocation $allocation): array
{
    return $allocation->lines()->whereNotNull('client_id')->pluck('client_id')->unique()->sort()->values()->all();
}

/**
 * Esperas de bloqueo de filas de InnoDB en todo el servidor: la prueba de que los procesos compitieron. Otras bases
 * del mismo servidor también las suman.
 */
function lockWaits(): int
{
    return (int) DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_row_lock_waits'")->Value;
}

function currentInvoices(int $allocationId, ?int $clientId = null): int
{
    return Invoice::where('allocation_id', $allocationId)->whereIn('status', InvoiceStatus::currentStatuses())
        ->when($clientId, fn ($q) => $q->where('client_id', $clientId))->count();
}

// ---------------------------------------------------------------------------------------------------------------------
// Escenarios. Cada uno devuelve la lista de fallas de la ronda y deja en $report lo observado.
// ---------------------------------------------------------------------------------------------------------------------

/**
 * Emisión: N borradores emitidos a la vez con el mismo timbrado, más un borrador que todos intentan emitir.
 */
$scenarios['emision'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $stamp = stampId();
    $start = InvoiceStamp::find($stamp)->next_number;
    $shared = makeDraft(InvoiceCondition::CASH, $cashier);
    $own = collect(range(1, $processes))->map(fn () => makeDraft(InvoiceCondition::CASH, $cashier));

    $ops = $own->map(function (Invoice $invoice, int $i) use ($shared, $stamp) {
        $pair = [
            ['op' => 'issue', 'target' => 'compartido', 'invoice' => $shared->id, 'stamp' => $stamp],
            ['op' => 'issue', 'target' => 'propio', 'invoice' => $invoice->id, 'stamp' => $stamp],
        ];

        return $i % 2 ? array_reverse($pair) : $pair;
    })->all();

    $summary = classify(launch($database, $ops), ['issue' => ['INVOICE_NOT_ISSUABLE']]);
    $failures = $summary['failures'];

    ($summary['ok']['issue compartido'] ?? 0) === 1 || $failures[] = 'El borrador compartido se emitió '.($summary['ok']['issue compartido'] ?? 0).' veces (esperada 1).';
    ($summary['ok']['issue propio'] ?? 0) === $processes || $failures[] = 'Borradores propios emitidos: '.($summary['ok']['issue propio'] ?? 0)." de {$processes}.";

    $ids = $own->pluck('id')->push($shared->id);
    $numbers = Invoice::whereIn('id', $ids)->whereNotNull('number')->pluck('number');
    $stampModel = InvoiceStamp::find($stamp);
    $expected = collect(range($start, $start + $processes))->map(fn (int $n) => $stampModel->formatNumber($n));

    $numbers->duplicates()->isEmpty() || $failures[] = 'Números repetidos: '.$numbers->duplicates()->implode(', ');
    $numbers->sort()->values()->all() === $expected->all() || $failures[] = 'La numeración no es correlativa: '.$numbers->sort()->implode(', ');
    $stampModel->next_number === $start + $processes + 1 || $failures[] = "El timbrado avanzó a {$stampModel->next_number} (esperado ".($start + $processes + 1).').';

    $report = sprintf('%d emitidas (%s a %s), compartido: %d rechazos INVOICE_NOT_ISSUABLE', $numbers->count(), $expected->first(), $expected->last(), $summary['codes']['issue INVOICE_NOT_ISSUABLE'] ?? 0);

    return $failures;
};

/**
 * Pagos: N procesos pagan la misma factura a crédito con importes que juntos superan el saldo.
 */
$scenarios['pagos'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $invoice = app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), stampId(), $cashier);
    $total = (int) $invoice->total;
    $fits = max(2, intdiv($processes, 2));
    // Entran $fits pagos y queda un resto menor que un pago: los demás reciben PAYMENT_EXCEEDS_BALANCE.
    $amount = intdiv($total, $fits) - 1;

    $ops = array_fill(0, $processes, [['op' => 'pay', 'target' => 'factura', 'invoice' => $invoice->id, 'amount' => $amount]]);
    $summary = classify(launch($database, $ops), ['pay' => ['PAYMENT_EXCEEDS_BALANCE', 'INVOICE_ALREADY_PAID']]);
    $failures = $summary['failures'];

    $payments = Payment::where('invoice_id', $invoice->id)->registered()->get();
    $paid = (int) $payments->sum(fn (Payment $p) => (int) $p->amount);

    ($summary['ok']['pay factura'] ?? 0) === $fits || $failures[] = 'Pagos aceptados: '.($summary['ok']['pay factura'] ?? 0)." (esperados {$fits}).";
    $paid <= $total || $failures[] = "Lo pagado ({$paid}) supera el total ({$total}).";
    $paid === $fits * $amount || $failures[] = "Lo pagado ({$paid}) no coincide con los pagos aceptados ({$fits} × {$amount}).";
    $payments->pluck('receipt_number')->duplicates()->isEmpty() || $failures[] = 'Recibos repetidos en la factura.';

    $report = sprintf('total %d, %d pagos de %d aceptados, saldo %s, rechazos: %s', $total, $payments->count(), $amount, $invoice->refresh()->balance(), json_encode($summary['codes']));

    return $failures;
};

/**
 * Recibos: pagos simultáneos sobre varias facturas a crédito; todos comparten la serie REC-.
 */
$scenarios['recibos'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $stamp = stampId();
    $invoices = collect(range(1, $processes))->map(fn () => app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), $stamp, $cashier));
    $perProcess = 5;
    $before = Payment::max('id') ?? 0;

    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => collect(range(0, $perProcess - 1))->map(fn (int $j) => [
        'op' => 'pay', 'target' => 'recibo', 'invoice' => $invoices[($i + $j) % $processes]->id, 'amount' => 1000,
    ])->all())->all();

    $summary = classify(launch($database, $ops), []);
    $failures = $summary['failures'];

    $receipts = Payment::where('id', '>', $before)->whereIn('invoice_id', $invoices->pluck('id'))->pluck('receipt_number');

    ($summary['ok']['pay recibo'] ?? 0) === $processes * $perProcess || $failures[] = 'Pagos aceptados: '.($summary['ok']['pay recibo'] ?? 0).' de '.($processes * $perProcess).'.';
    $receipts->count() === $processes * $perProcess || $failures[] = "Recibos guardados: {$receipts->count()}.";
    $receipts->contains(null) && $failures[] = 'Hay pagos a crédito sin recibo.';
    $receipts->duplicates()->isEmpty() || $failures[] = 'Recibos repetidos: '.$receipts->duplicates()->implode(', ');

    $sorted = $receipts->sort()->values();
    $report = sprintf('%d recibos únicos (%s a %s)', $receipts->unique()->count(), $sorted->first(), $sorted->last());

    return $failures;
};

/**
 * Facturación por responsable: el mismo reparto y cliente facturados por todos a la vez; después, todos emiten esas
 * facturas. Una vigente por cliente y versión, y ninguna porción facturada por más de su importe (R8).
 */
$scenarios['responsable'] = function (int $round) use ($database, $processes, $admin, &$report): array {
    $allocation = WorkOrderAllocation::where('work_order_id', allocatedWorkOrderId())->where('status', AllocationStatus::CONFIRMED)->firstOrFail();
    clearAllocation($allocation, $admin);
    $clients = responsibleClients($allocation);

    $ops = collect(range(0, $processes - 1))->map(function (int $i) use ($allocation, $clients) {
        $pair = array_map(fn (int $client) => ['op' => 'bill', 'target' => "cliente {$client}", 'allocation' => $allocation->id, 'client' => $client], array_slice($clients, 0, 2));

        return $i % 2 ? array_reverse($pair) : $pair;
    })->all();

    $billing = classify(launch($database, $ops), ['bill' => ['WORK_ORDER_ALREADY_INVOICED']]);
    $failures = $billing['failures'];

    foreach (array_slice($clients, 0, 2) as $client) {
        ($billing['ok']["bill cliente {$client}"] ?? 0) === 1 || $failures[] = "Facturas generadas para el cliente {$client}: ".($billing['ok']["bill cliente {$client}"] ?? 0).' (esperada 1).';
        currentInvoices($allocation->id, $client) === 1 || $failures[] = "Facturas vigentes del cliente {$client}: ".currentInvoices($allocation->id, $client).'.';
    }

    $drafts = Invoice::where('allocation_id', $allocation->id)->where('status', InvoiceStatus::DRAFT)->pluck('id');
    $stamp = stampId();

    $ops = collect(range(0, $processes - 1))->map(function (int $i) use ($drafts, $stamp) {
        $pair = $drafts->map(fn (int $id) => ['op' => 'issue', 'target' => "factura {$id}", 'invoice' => $id, 'stamp' => $stamp])->all();

        return $i % 2 ? array_reverse($pair) : $pair;
    })->all();

    $issuing = classify(launch($database, $ops), ['issue' => ['INVOICE_NOT_ISSUABLE']]);
    $failures = [...$failures, ...$issuing['failures']];

    foreach ($drafts as $id) {
        ($issuing['ok']["issue factura {$id}"] ?? 0) === 1 || $failures[] = "La factura {$id} se emitió ".($issuing['ok']["issue factura {$id}"] ?? 0).' veces (esperada 1).';
    }

    $billed = app(AllocationBillingService::class)->billedByLine($allocation, issuedOnly: true);

    foreach ($allocation->lines()->get() as $line) {
        bccomp($billed[$line->id] ?? '0.00', (string) $line->amount, 2) <= 0 || $failures[] = "La porción {$line->id} quedó facturada por {$billed[$line->id]} (importe {$line->amount}).";
    }

    $report = sprintf('reparto %d: %d facturas, %s rechazos al facturar y %s al emitir', $allocation->id, $drafts->count(), $billing['codes']['bill WORK_ORDER_ALREADY_INVOICED'] ?? 0, $issuing['codes']['issue INVOICE_NOT_ISSUABLE'] ?? 0);

    return $failures;
};

/**
 * Confirmación del reparto: la mitad de los procesos confirma el borrador nuevo y la otra mitad factura la versión
 * confirmada. Nunca queda una versión sustituida con factura vigente (R-1) ni dos versiones confirmadas.
 */
$scenarios['reparto'] = function (int $round) use ($database, $processes, $admin, $cashier, &$report): array {
    $workOrderId = allocatedWorkOrderId();
    $confirmed = WorkOrderAllocation::where('work_order_id', $workOrderId)->where('status', AllocationStatus::CONFIRMED)->firstOrFail();
    clearAllocation($confirmed, $admin);
    $draft = WorkOrderAllocation::where('work_order_id', $workOrderId)->where('status', AllocationStatus::DRAFT)->first()
        ?? app(AllocationService::class)->generate($confirmed->workOrder, $cashier);
    $clients = responsibleClients($confirmed);

    // Para que gane cada lado en alguna ronda: en las impares la facturación sale 50 ms tarde; en las pares, la
    // confirmación. Siguen compitiendo: el que llega después espera el bloqueo del siniestro.
    $billDelay = $round % 2 ? 50 : 0;
    $confirmDelay = $round % 2 ? 0 : 50;

    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => [$i % 2
        ? ['op' => 'bill', 'target' => "versión {$confirmed->version}", 'allocation' => $confirmed->id, 'client' => $clients[intdiv($i, 2) % count($clients)], 'delay_ms' => $billDelay]
        : ['op' => 'confirm', 'target' => "versión {$draft->version}", 'allocation' => $draft->id, 'delay_ms' => $confirmDelay],
    ])->all();

    $summary = classify(launch($database, $ops), [
        'confirm' => ['ALLOCATION_HAS_INVOICES', 'ALLOCATION_NOT_EDITABLE'],
        'bill' => ['ALLOCATION_NOT_CONFIRMED', 'WORK_ORDER_ALREADY_INVOICED'],
    ]);
    $failures = $summary['failures'];

    $versions = WorkOrderAllocation::where('work_order_id', $workOrderId)->get();
    $confirmedCount = $versions->where('status', AllocationStatus::CONFIRMED)->count();
    $confirmations = $summary['ok']["confirm versión {$draft->version}"] ?? 0;

    $confirmedCount === 1 || $failures[] = "Versiones confirmadas: {$confirmedCount}.";
    $versions->where('status', AllocationStatus::DRAFT)->count() <= 1 || $failures[] = 'Más de un borrador del reparto.';
    $confirmations <= 1 || $failures[] = "El borrador se confirmó {$confirmations} veces.";
    // Que ninguna versión sustituida quede con facturado neto (R-1) lo comprueba I-2 al final de la ronda.

    $report = sprintf(
        'versión %d contra %d: %s; facturas de la %d: %d; %s',
        $draft->version, $confirmed->version, $confirmations ? 'ganó la confirmación' : 'ganó la facturación',
        $confirmed->version, Invoice::where('allocation_id', $confirmed->id)->whereIn('status', InvoiceStatus::currentStatuses())->count(),
        json_encode($summary['codes'], JSON_UNESCAPED_UNICODE)
    );

    return $failures;
};

/**
 * Una caja nueva por ronda, con el cajero de la demo como único autorizado.
 */
function cashRegisterFor(User $user, string $scenario, int $round): CashRegister
{
    $register = CashRegister::create(['name' => "Concurrencia {$scenario} ".Str::lower(Str::random(6))." r{$round}"]);
    $register->users()->sync([$user->id]);

    return $register;
}

/**
 * Apertura (COB-02, regla 7): todos abren la misma caja a la vez. Una sola sesión sin cerrar por caja.
 */
$scenarios['apertura'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $register = cashRegisterFor($cashier, 'apertura', $round);

    $ops = array_fill(0, $processes, [['op' => 'open', 'target' => 'caja', 'register' => $register->id]]);
    $summary = classify(launch($database, $ops), ['open' => ['CASH_SESSION_ALREADY_OPEN']]);
    $failures = $summary['failures'];

    $sessions = CashSession::where('cash_register_id', $register->id)->get();

    ($summary['ok']['open caja'] ?? 0) === 1 || $failures[] = 'Aperturas aceptadas: '.($summary['ok']['open caja'] ?? 0).' (esperada 1).';
    $sessions->count() === 1 || $failures[] = "Sesiones de la caja: {$sessions->count()} (esperada 1).";

    // La caja queda cerrada: el cajero no debe tener sesiones abiertas para los demás escenarios.
    $sessions->each(fn (CashSession $session) => closeSession($session, $cashier));

    $report = sprintf('1 sesión, %d rechazos CASH_SESSION_ALREADY_OPEN', $summary['codes']['open CASH_SESSION_ALREADY_OPEN'] ?? 0);

    return $failures;
};

/**
 * Cobro y cierre (COB-04, regla 20): la mitad cobra en efectivo en la sesión y la otra mitad la cierra. Un solo cierre;
 * cada cobro entra antes del cierre o se rechaza, y el esperado guardado suma exactamente los cobros de la sesión.
 */
$scenarios['cierre'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $register = cashRegisterFor($cashier, 'cierre', $round);
    $session = app(CashSessionService::class)->open(['cash_register_id' => $register->id, 'opening_amount' => 0], $cashier);
    $stamp = stampId();
    $perProcess = 6;

    // Cada proceso que cobra tiene su factura (no esperan entre ellos) y los cierres salen 100 ms tarde: así algunos
    // cobros entran antes del cierre y otros se rechazan.
    $ops = collect(range(0, $processes - 1))->map(function (int $i) use ($session, $stamp, $cashier, $perProcess) {
        if ($i % 2) {
            return [['op' => 'close', 'target' => 'sesión', 'session' => $session->id, 'delay_ms' => 100]];
        }

        $invoice = app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), $stamp, $cashier);

        return collect(range(1, $perProcess))->map(fn () => [
            'op' => 'cashpay', 'target' => 'cobro', 'invoice' => $invoice->id, 'session' => $session->id, 'amount' => 1000, 'delay_ms' => 25,
        ])->all();
    })->all();

    $summary = classify(launch($database, $ops), [
        'close' => ['CASH_SESSION_NOT_OPEN'],
        'cashpay' => ['CASH_SESSION_NOT_OPEN'],
    ]);
    $failures = $summary['failures'];

    $session->refresh();
    $payments = Payment::where('cash_session_id', $session->id)->get();
    $total = (int) $payments->sum(fn (Payment $p) => (int) $p->amount);

    ($summary['ok']['close sesión'] ?? 0) === 1 || $failures[] = 'Cierres aceptados: '.($summary['ok']['close sesión'] ?? 0).' (esperado 1).';
    $session->status->value === 'closed' || $failures[] = "La sesión quedó {$session->status->value}.";
    $payments->count() === ($summary['ok']['cashpay cobro'] ?? 0) || $failures[] = "Cobros en la sesión: {$payments->count()}; aceptados: ".($summary['ok']['cashpay cobro'] ?? 0).'.';
    (int) $session->expected_cash === $total || $failures[] = "El esperado guardado ({$session->expected_cash}) no suma los cobros de la sesión ({$total}).";
    $payments->contains(fn (Payment $p) => $p->created_at->gt($session->closed_at)) && $failures[] = 'Hay cobros registrados después del cierre.';

    $report = sprintf('%d cobros antes del cierre (esperado %s), %s', $payments->count(), $session->expected_cash, json_encode($summary['codes']));

    return $failures;
};

/**
 * Anular la nota de crédito contra confirmar la versión nueva (SIN-05, la carrera de R-1): la versión confirmada tiene su
 * factura emitida y acreditada entera, y hay un borrador listo. La mitad anula la nota y la otra mitad confirma el
 * borrador. Gana un solo lado: la nota anulada con la versión sin cambios, o la versión nueva con la nota registrada.
 */
$scenarios['nota'] = function (int $round) use ($database, $processes, $admin, $cashier, &$report): array {
    $workOrderId = allocatedWorkOrderId();
    $confirmed = WorkOrderAllocation::where('work_order_id', $workOrderId)->where('status', AllocationStatus::CONFIRMED)->firstOrFail();
    clearAllocation($confirmed, $admin);
    $draft = WorkOrderAllocation::where('work_order_id', $workOrderId)->where('status', AllocationStatus::DRAFT)->first()
        ?? app(AllocationService::class)->generate($confirmed->workOrder, $cashier);

    $invoice = app(InvoiceService::class)->issue(
        app(InvoiceService::class)->generateForAllocation($confirmed, responsibleClients($confirmed)[0], $cashier), stampId(), $cashier
    );
    $note = app(CreditNoteService::class)->register($invoice, [
        'number' => sprintf('001-009-%07d', random_int(1, 9999999)),
        'stamp_number' => '12345678',
        'issue_date' => now()->toDateString(),
        'reason' => 'Prueba de concurrencia (SIN-05)',
        'reason_code' => 'insurer_adjustment',
        'items' => $invoice->items()->get()->map(fn (InvoiceItem $item) => ['invoice_item_id' => $item->id, 'amount' => (int) $item->total])->all(),
    ], $admin);

    // Como en `reparto`, la ventaja de 50 ms se alterna para que gane cada lado en alguna ronda.
    $cancelDelay = $round % 2 ? 50 : 0;
    $confirmDelay = $round % 2 ? 0 : 50;

    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => [$i % 2
        ? ['op' => 'cancelnote', 'target' => 'nota', 'note' => $note->id, 'delay_ms' => $cancelDelay]
        : ['op' => 'confirm', 'target' => "versión {$draft->version}", 'allocation' => $draft->id, 'delay_ms' => $confirmDelay],
    ])->all();

    $summary = classify(launch($database, $ops), [
        'cancelnote' => ['CREDIT_NOTE_ALLOCATION_SUPERSEDED', 'CREDIT_NOTE_NOT_CANCELLABLE'],
        'confirm' => ['ALLOCATION_HAS_INVOICES', 'ALLOCATION_NOT_EDITABLE'],
    ]);
    $failures = $summary['failures'];

    $cancellations = $summary['ok']['cancelnote nota'] ?? 0;
    $confirmations = $summary['ok']["confirm versión {$draft->version}"] ?? 0;
    $noteStatus = $note->refresh()->status->value;
    $draftStatus = $draft->refresh()->status;

    $cancellations + $confirmations === 1 || $failures[] = "Ganaron {$cancellations} anulaciones y {$confirmations} confirmaciones (esperado un solo lado).";
    $confirmations === 1 && $noteStatus !== 'registered' && $failures[] = "Se confirmó la versión nueva y la nota quedó {$noteStatus} (R-1).";
    $cancellations === 1 && $draftStatus !== AllocationStatus::DRAFT && $failures[] = "Se anuló la nota y el borrador quedó {$draftStatus->value}.";

    $report = sprintf('%s; %s', $confirmations ? 'ganó la confirmación' : 'ganó la anulación', json_encode($summary['codes'], JSON_UNESCAPED_UNICODE));

    return $failures;
};

/**
 * Presupuesto aprobado y autorizado entero por la aseguradora, con una línea de mano de obra a su cargo, y su OT completada.
 */
function completedInsurerWorkOrder(Budget $budget, string $description, User $admin): WorkOrder
{
    $budgets = app(BudgetService::class);

    if ($budget->status !== BudgetStatus::DRAFT) {
        fail("El presupuesto {$budget->code} no está en borrador.");
    }

    $data = $budgets->prepareCatalogItem([
        'type' => BudgetItemType::LABOR->value, 'description' => $description, 'quantity' => 1, 'unit_price' => 1000000,
        'responsibility' => BudgetItemResponsibility::INSURER->value,
    ]);
    $budgets->ensureResponsibilityAllowed($budget, $data);
    $budget->items()->create([...$data, 'total' => $budgets->itemTotal(1, 1000000)]);
    $budgets->recalculateBudget($budget);
    $budgets->send($budget->refresh());

    app(InsurerAuthorizationService::class)->register($budget, [
        'amounts_include_tax' => false, 'decided_at' => now()->toDateString(), 'channel' => 'email',
        'items' => $budget->items()->get()->where('responsibility', BudgetItemResponsibility::INSURER)
            ->map(fn ($item) => ['budget_item_id' => $item->id, 'decision' => InsurerAuthorizationDecision::AUTHORIZED->value])->values()->all(),
    ], $admin);
    $budgets->approve($budget->refresh(), $admin);

    $workOrders = app(WorkOrderService::class);
    $workOrder = $workOrders->createFromBudget($budget->refresh(), Mechanic::orderBy('id')->firstOrFail(), $admin->id);
    $workOrders->start($workOrder);

    foreach ($workOrder->items()->orderBy('id')->get() as $item) {
        $workOrders->startItem($workOrder, $item);
        $workOrders->completeItem($workOrder, $item->refresh());
    }

    $workOrder->parts()->get()->each(fn (WorkOrderPart $line) => app(WorkOrderPartService::class)->consume($workOrder, $line, [
        'quantity_used' => $line->quantity, 'notes' => null,
    ], $workOrder->mechanic->user ?? $admin));

    return $workOrders->complete($workOrder, $admin->id);
}

/**
 * El siniestro C07 de la demo (abierto y sin OT) con deducible y dos OT completadas: la del presupuesto inicial y la de
 * un complementario (SIN-01). Se arma una vez y las rondas lo reutilizan.
 *
 * @return array{0: Claim, 1: list<WorkOrder>}
 */
function deductibleClaim(User $admin): array
{
    $claim = Claim::where('claim_number', 'SDS-2026-0457')->first() ?? fail('La demo no tiene el siniestro de C07 (SDS-2026-0457).');
    $done = fn () => WorkOrder::where('reception_id', $claim->reception_id)->whereHas('closing')->orderBy('id')->get();

    if ($done()->count() < 2) {
        $claim = app(ClaimService::class)->update($claim, ['deductible_amount' => 100000]);
        $initial = Budget::where('reception_id', $claim->reception_id)->whereNull('parent_budget_id')->orderBy('id')->firstOrFail();
        completedInsurerWorkOrder($initial, 'Chapería del paragolpes (SIN-05)', $admin);
        $supplement = app(BudgetService::class)->create(['reception_id' => $claim->reception_id, 'parent_budget_id' => $initial->id], $admin->id);
        completedInsurerWorkOrder($supplement, 'Pintura del paragolpes (SIN-05)', $admin);
    }

    return [$claim->refresh(), $done()->take(2)->values()->all()];
}

/**
 * Deducible entre dos OT del mismo siniestro (SIN-05): cada una tiene un borrador con el deducible entero y todos los
 * confirman a la vez. Se confirma uno solo; el otro, ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM.
 */
$scenarios['deducible'] = function (int $round) use ($database, $processes, $admin, &$report): array {
    [$claim, $workOrders] = deductibleClaim($admin);
    $allocations = app(AllocationService::class);

    // Libera el deducible: borra los borradores y deja cada OT con una versión confirmada sin deducible.
    foreach ($workOrders as $workOrder) {
        WorkOrderAllocation::where('work_order_id', $workOrder->id)->where('status', AllocationStatus::DRAFT)->get()
            ->each(fn (WorkOrderAllocation $draft) => $allocations->delete($draft));
        $current = WorkOrderAllocation::where('work_order_id', $workOrder->id)->where('status', AllocationStatus::CONFIRMED)->first();

        if (! $current || bccomp((string) $current->deductible_amount, '0', 2) !== 0) {
            $draft = $allocations->generate($workOrder, $admin);
            $allocations->update($draft, ['deductible_amount' => 0]);
            $allocations->confirm($draft, $admin);
        }
    }

    $drafts = collect($workOrders)->map(function (WorkOrder $workOrder) use ($allocations, $admin, $claim) {
        $draft = $allocations->generate($workOrder, $admin);

        return $allocations->update($draft, ['deductible_amount' => $claim->deductible_amount]);
    });

    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => [[
        'op' => 'confirm', 'target' => "OT {$workOrders[$i % 2]->code}", 'allocation' => $drafts[$i % 2]->id, 'delay_ms' => 0,
    ]])->all();

    $summary = classify(launch($database, $ops), ['confirm' => ['ALLOCATION_DEDUCTIBLE_EXCEEDS_CLAIM', 'ALLOCATION_NOT_EDITABLE']]);
    $failures = $summary['failures'];
    $confirmations = array_sum($summary['ok']);

    $confirmations === 1 || $failures[] = "Se confirmaron {$confirmations} borradores con el deducible entero (esperado 1).";

    $report = sprintf('deducible %s, %d confirmación; %s', $claim->deductible_amount, $confirmations, json_encode($summary['codes'], JSON_UNESCAPED_UNICODE));

    return $failures;
};

/**
 * Acreditación (CON-02a): sobre un mismo cobro por transferencia, procesos que confirman, rechazan y anulan el cobro a la
 * vez. Una sola acreditación por cobro (columna única `open_payment_id`), ninguna si la anulación del cobro llegó antes,
 * y nunca un cobro anulado con la acreditación confirmada.
 */
$scenarios['acreditacion'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $invoice = app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), stampId(), $cashier);
    $payment = app(PaymentService::class)->register($invoice, [
        'amount' => (int) $invoice->total,
        'method' => PaymentMethod::TRANSFER->value,
        'reference' => 'CON-02a',
        'bank' => 'Banco de prueba',
    ], $cashier);
    $account = BankAccount::create([
        'name' => 'Concurrencia '.Str::lower(Str::random(8)),
        'bank_name' => 'Banco de prueba',
        'account_type' => 'checking',
        'account_number' => 'CON02A-'.Str::upper(Str::random(10)),
    ]);
    $balance = (string) $invoice->refresh()->balance();

    // Con la anulación del cobro solo en la mitad de las rondas: en las otras compiten solo las acreditaciones.
    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => [match (true) {
        $i === 0 && $round % 2 === 0 => ['op' => 'cancelpay', 'target' => 'cobro', 'payment' => $payment->id],
        $i % 3 === 1 => ['op' => 'reject', 'target' => 'cobro', 'payment' => $payment->id],
        default => ['op' => 'settle', 'target' => 'cobro', 'payment' => $payment->id, 'account' => $account->id, 'amount' => (int) $payment->amount],
    }])->all();

    $summary = classify(launch($database, $ops), [
        'settle' => ['PAYMENT_ALREADY_SETTLED', 'PAYMENT_NOT_SETTLEABLE'],
        'reject' => ['PAYMENT_ALREADY_SETTLED', 'PAYMENT_NOT_SETTLEABLE'],
        'cancelpay' => ['PAYMENT_SETTLED'],
    ]);
    $failures = $summary['failures'];

    $payment->refresh();
    $settlements = PaymentSettlement::where('payment_id', $payment->id)->get();
    $open = $settlements->whereNotNull('open_payment_id');
    $confirmed = $settlements->where('status', PaymentSettlementStatus::CONFIRMED)->count();
    $accepted = ($summary['ok']['settle cobro'] ?? 0) + ($summary['ok']['reject cobro'] ?? 0);
    $cancelled = $payment->status === PaymentStatus::CANCELLED;

    $open->count() <= 1 || $failures[] = "El cobro tiene {$open->count()} acreditaciones vigentes.";
    $settlements->count() === $accepted || $failures[] = "Filas de acreditación: {$settlements->count()}; operaciones aceptadas: {$accepted}.";
    // Gana una acreditación, o la anulación del cobro antes que ninguna. Con el rechazo ganador, anular el cobro es lo esperado.
    $accepted <= 1 || $failures[] = "Se aceptaron {$accepted} acreditaciones del mismo cobro.";
    $accepted === 1 || $cancelled || $failures[] = 'Ninguna acreditación se aceptó y el cobro sigue registrado.';
    ! ($cancelled && $confirmed > 0) || $failures[] = 'El cobro quedó anulado con la acreditación confirmada.';
    $cancelled || (string) $invoice->refresh()->balance() === $balance || $failures[] = 'La acreditación cambió el saldo de la factura.';

    $report = sprintf('cobro %s, %d confirmadas, %d rechazadas, cobro %s, rechazos: %s', $payment->receipt_number ?? $payment->id, $confirmed,
        $settlements->where('status', PaymentSettlementStatus::REJECTED)->count(), $cancelled ? 'anulado' : 'registrado', json_encode($summary['codes']));

    return $failures;
};

/**
 * Liquidación de tarjeta (CON-02b): tres cobros con tarjeta de dos facturas (A y B de la primera, C de la segunda).
 * Compiten a la vez liquidaciones de {A, B} con el mismo número, de {C, B} con otro número (comparten B, pedido en
 * orden inverso), el rechazo de C y, en las rondas pares, la anulación de B. Cada cobro queda como máximo en una
 * acreditación vigente, un número no se repite en la procesadora, una liquidación aceptada tiene todas sus líneas y
 * nunca queda un cobro anulado con la acreditación confirmada.
 */
$scenarios['liquidacion'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $first = app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), stampId(), $cashier);
    $second = app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), stampId(), $cashier);
    $card = fn (Invoice $invoice, int $amount) => app(PaymentService::class)->register($invoice, [
        'amount' => $amount,
        'method' => PaymentMethod::CARD->value,
        'reference' => 'CON-02b',
    ], $cashier);
    $half = intdiv((int) $first->total, 2);
    $payments = ['A' => $card($first, $half), 'B' => $card($first, $half), 'C' => $card($second, (int) $second->total)];
    $account = BankAccount::create([
        'name' => 'Concurrencia '.Str::lower(Str::random(8)),
        'bank_name' => 'Banco de prueba',
        'account_type' => 'checking',
        'account_number' => 'CON02B-'.Str::upper(Str::random(10)),
    ]);
    $processor = CardProcessor::create(['name' => 'Procesadora '.Str::lower(Str::random(8))]);
    $balances = [$first->id => (string) $first->refresh()->balance(), $second->id => (string) $second->refresh()->balance()];
    $amount = fn (string ...$keys) => (int) collect($keys)->sum(fn (string $key) => $payments[$key]->amount);
    $settle = fn (string $target, string $number, array $keys) => [
        'op' => 'cardsettle', 'target' => $target, 'processor' => $processor->id, 'account' => $account->id, 'number' => $number,
        'payments' => array_map(fn (string $key) => $payments[$key]->id, $keys), 'amount' => $amount(...$keys),
    ];

    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => [match (true) {
        $i === 0 && $round % 2 === 0 => ['op' => 'cancelpay', 'target' => 'B', 'payment' => $payments['B']->id],
        $i === 1 => ['op' => 'reject', 'target' => 'C', 'payment' => $payments['C']->id],
        $i % 2 === 0 => $settle('AB', "001-001-{$round}0001", ['A', 'B']),
        default => $settle('CB', "001-001-{$round}0002", ['C', 'B']),
    }])->all();

    $summary = classify(launch($database, $ops), [
        'cardsettle' => ['PAYMENT_ALREADY_SETTLED', 'PAYMENT_NOT_SETTLEABLE', 'CARD_SETTLEMENT_DUPLICATED'],
        'reject' => ['PAYMENT_ALREADY_SETTLED'],
        'cancelpay' => ['PAYMENT_SETTLED'],
    ]);
    $failures = $summary['failures'];

    $ids = collect($payments)->map->id->all();
    $lines = PaymentSettlement::whereIn('payment_id', $ids)->get();
    $settlements = CardSettlement::where('card_processor_id', $processor->id)->withCount('lines')->get();
    $accepted = ($summary['ok']['cardsettle AB'] ?? 0) + ($summary['ok']['cardsettle CB'] ?? 0);

    foreach ($payments as $key => $payment) {
        $open = $lines->where('payment_id', $payment->id)->whereNotNull('open_payment_id')->count();
        $open <= 1 || $failures[] = "El cobro {$key} tiene {$open} acreditaciones vigentes.";
        $payment->refresh()->status !== PaymentStatus::CANCELLED
            || $lines->where('payment_id', $payment->id)->where('status', PaymentSettlementStatus::CONFIRMED)->isEmpty()
            || $failures[] = "El cobro {$key} quedó anulado con la acreditación confirmada.";
    }

    $settlements->count() === $accepted || $failures[] = "Liquidaciones: {$settlements->count()}; registros aceptados: {$accepted}.";
    $settlements->every(fn (CardSettlement $s) => $s->lines_count === 2) || $failures[] = 'Una liquidación quedó sin todas sus líneas.';
    $settlements->groupBy('document_number')->every(fn ($group) => $group->count() === 1) || $failures[] = 'Un número de liquidación se repitió en la procesadora.';
    // B está en las dos: a lo sumo una de ellas se acepta.
    $accepted <= 1 || $failures[] = "Se aceptaron {$accepted} liquidaciones con el cobro B.";
    $accepted === 1 || $payments['B']->status === PaymentStatus::CANCELLED
        || $failures[] = 'Ninguna liquidación se aceptó y el cobro B sigue registrado.';

    foreach ([$first, $second] as $invoice) {
        $invoice->refresh();
        $cancelledHere = collect($payments)->contains(fn (Payment $p) => $p->invoice_id === $invoice->id && $p->status === PaymentStatus::CANCELLED);
        $cancelledHere || (string) $invoice->balance() === $balances[$invoice->id] || $failures[] = "La liquidación cambió el saldo de la factura {$invoice->number}.";
    }

    $report = sprintf('liquidaciones %s, cobro B %s, rechazo de C %s, códigos: %s', $settlements->pluck('document_number')->join(', ') ?: 'ninguna',
        $payments['B']->status === PaymentStatus::CANCELLED ? 'anulado' : 'registrado', isset($summary['ok']['reject C']) ? 'aceptado' : 'no', json_encode($summary['codes']));

    return $failures;
};

/**
 * Lote de pago (CON-03): lotes de A y B, lotes "cruzados" de C y B (líneas en orden inverso) y pagos sueltos de A, todos
 * por el saldo entero. El lote bloquea sus facturas por id: no hay deadlock, a lo sumo uno gana cada factura y un lote
 * rechazado no deja cobros sueltos.
 */
$scenarios['lote'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $invoices = collect(['A', 'B', 'C'])->mapWithKeys(fn (string $key) => [$key => app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), stampId(), $cashier)]);
    $client = $invoices['A']->client_id;
    $line = fn (string $key) => ['invoice_id' => $invoices[$key]->id, 'amount' => (int) $invoices[$key]->total];
    $tag = Str::upper(Str::random(6));

    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => [match ($i % 3) {
        0 => ['op' => 'batch', 'target' => 'AB', 'client' => $client, 'reference' => "AB-{$tag}-{$i}", 'lines' => [$line('A'), $line('B')]],
        1 => ['op' => 'batch', 'target' => 'CB', 'client' => $client, 'reference' => "CB-{$tag}-{$i}", 'lines' => [$line('C'), $line('B')]],
        default => ['op' => 'pay', 'target' => 'A', 'invoice' => $invoices['A']->id, 'amount' => (int) $invoices['A']->total],
    }])->all();

    $summary = classify(launch($database, $ops), [
        'batch' => ['PAYMENT_BATCH_EXCEEDS_BALANCE', 'PAYMENT_EXCEEDS_BALANCE', 'INVOICE_ALREADY_PAID'],
        'pay' => ['PAYMENT_EXCEEDS_BALANCE', 'INVOICE_ALREADY_PAID'],
    ]);
    $failures = $summary['failures'];

    $ids = $invoices->map->id->all();
    $payments = Payment::whereIn('invoice_id', $ids)->registered()->get();
    $batches = PaymentBatch::where('reference', 'like', "%-{$tag}-%")->withCount('payments')->get();
    $batchesOk = ($summary['ok']['batch AB'] ?? 0) + ($summary['ok']['batch CB'] ?? 0);

    foreach ($invoices as $key => $invoice) {
        $paid = (int) $payments->where('invoice_id', $invoice->id)->sum(fn (Payment $p) => (int) $p->amount);
        $paid <= (int) $invoice->total || $failures[] = "Lo pagado de {$key} ({$paid}) supera su total.";
    }

    $batches->count() === $batchesOk || $failures[] = "Lotes guardados: {$batches->count()}; aceptados: {$batchesOk}.";
    $batches->every(fn (PaymentBatch $b) => $b->payments_count === 2) || $failures[] = 'Un lote quedó sin todos sus cobros.';
    $payments->whereNotNull('payment_batch_id')->count() === 2 * $batches->count() || $failures[] = 'Hay cobros de un lote que no se guardó.';
    // B está en los dos tipos de lote y A en el lote AB y en los sueltos: a lo sumo uno gana cada factura.
    $batchesOk <= 1 || $failures[] = "Se aceptaron {$batchesOk} lotes con la factura B.";
    $batchesOk === 1 || ($summary['ok']['pay A'] ?? 0) === 1 || $failures[] = 'No se aceptó ningún cobro.';
    $payments->pluck('receipt_number')->filter()->duplicates()->isEmpty() || $failures[] = 'Recibos repetidos.';

    $report = sprintf('lotes %s, sueltos de A %d, códigos: %s', $batches->map(fn (PaymentBatch $b) => "{$b->code} (".Str::before($b->reference, '-').')')->join(', ') ?: 'ninguno',
        $summary['ok']['pay A'] ?? 0, json_encode($summary['codes']));

    return $failures;
};

/**
 * Conciliación (CON-04): sobre una acreditación confirmada, procesos que la marcan a la vez en la conciliación abierta de
 * su cuenta y, en las rondas pares, la anulación de la acreditación; además, procesos que abren a la vez una conciliación
 * de otra cuenta. La marca queda una sola vez (columna única `open_movement_key`), nunca sobre una acreditación anulada,
 * y cada cuenta tiene una sola conciliación abierta (`open_bank_account_id`).
 */
$scenarios['conciliacion'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $invoice = app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), stampId(), $cashier);
    $payment = app(PaymentService::class)->register($invoice, [
        'amount' => (int) $invoice->total,
        'method' => PaymentMethod::TRANSFER->value,
        'reference' => 'CON-04',
        'bank' => 'Banco de prueba',
    ], $cashier);
    $account = fn () => BankAccount::create([
        'name' => 'Concurrencia '.Str::lower(Str::random(8)),
        'bank_name' => 'Banco de prueba',
        'account_type' => 'checking',
        'account_number' => 'CON04-'.Str::upper(Str::random(10)),
    ]);
    [$marked, $opened] = [$account(), $account()];
    $settlement = app(PaymentSettlementService::class)->confirm($payment, [
        'bank_account_id' => $marked->id,
        'credited_on' => now()->toDateString(),
        'credited_amount' => (int) $payment->amount,
    ], $cashier);
    $period = ['period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->toDateString()];
    $reconciliation = app(BankReconciliationService::class)->create(['bank_account_id' => $marked->id, ...$period], $cashier);

    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => [match (true) {
        $i === 0 && $round % 2 === 0 => ['op' => 'cancelsettle', 'target' => 'acreditacion', 'settlement' => $settlement->id],
        $i % 3 === 2 => ['op' => 'reconopen', 'target' => 'cuenta', 'account' => $opened->id, ...$period],
        // Cada cuatro rondas las marcas llegan un poco después: así también gana la anulación.
        default => ['op' => 'reconmark', 'target' => 'acreditacion', 'reconciliation' => $reconciliation->id, 'settlement' => $settlement->id,
            'delay_ms' => $round % 4 === 0 ? 50 : 0],
    }])->all();

    $summary = classify(launch($database, $ops), [
        'reconmark' => ['MOVEMENT_ALREADY_RECONCILED', 'MOVEMENT_NOT_RECONCILABLE'],
        'cancelsettle' => ['SETTLEMENT_RECONCILED'],
        'reconopen' => ['BANK_RECONCILIATION_OPEN_EXISTS'],
    ]);
    $failures = $summary['failures'];

    $items = BankReconciliationItem::where('payment_settlement_id', $settlement->id)->get();
    $cancelled = $settlement->refresh()->status === PaymentSettlementStatus::CANCELLED;
    $marks = $summary['ok']['reconmark acreditacion'] ?? 0;
    $openCount = BankReconciliation::where('bank_account_id', $opened->id)->count();

    $items->count() <= 1 || $failures[] = "La acreditación quedó marcada {$items->count()} veces.";
    $items->count() === $marks || $failures[] = "Marcas guardadas: {$items->count()}; aceptadas: {$marks}.";
    ! ($cancelled && $items->isNotEmpty()) || $failures[] = 'La acreditación quedó anulada y conciliada.';
    $cancelled || $marks === 1 || $failures[] = 'La acreditación sigue vigente y ninguna marca se aceptó.';
    $openCount === 1 || $failures[] = "La cuenta tiene {$openCount} conciliaciones abiertas.";

    $report = sprintf('marcas %d, acreditación %s, conciliaciones abiertas de la otra cuenta %d, códigos: %s', $items->count(),
        $cancelled ? 'anulada' : 'confirmada', $openCount, json_encode($summary['codes']));

    return $failures;
};

/**
 * Saldo a favor (COB-07 y COB-09): una nota de crédito sobre una factura cobrada entera deja un saldo a favor; procesos
 * que lo aplican a la vez a dos facturas del mismo cliente y que lo devuelven, cada uno por más de la mitad, y en las
 * rondas pares la anulación de la nota. A lo sumo gana uno: lo aplicado más lo devuelto nunca supera el saldo, y si la
 * nota se anuló no queda nada vigente sobre su saldo.
 */
$scenarios['saldo'] = function (int $round) use ($database, $processes, $cashier, $admin, &$report): array {
    $source = app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), stampId(), $cashier);
    app(PaymentService::class)->register($source, ['amount' => (int) $source->total, 'method' => PaymentMethod::TRANSFER->value, 'reference' => 'COB-07', 'bank' => 'Banco de prueba'], $cashier);
    $note = app(CreditNoteService::class)->register($source, [
        'number' => sprintf('001-009-%07d', random_int(1, 9999999)),
        'stamp_number' => '12345678',
        'issue_date' => now()->toDateString(),
        'reason' => 'Prueba de concurrencia (COB-09)',
        'reason_code' => 'discount',
        'items' => $source->items()->get()->map(fn (InvoiceItem $item) => ['invoice_item_id' => $item->id, 'amount' => (int) $item->total])->all(),
    ], $admin);
    $credit = ClientCredit::where('invoice_credit_note_id', $note->id)->first() ?? fail('La nota sobre lo cobrado no dejó saldo a favor.');
    $targets = [app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), stampId(), $cashier), app(InvoiceService::class)->issue(makeDraft(InvoiceCondition::CREDIT, $cashier), stampId(), $cashier)];
    $account = BankAccount::create([
        'name' => 'Concurrencia '.Str::lower(Str::random(8)),
        'bank_name' => 'Banco de prueba',
        'account_type' => 'checking',
        'account_number' => 'COB07-'.Str::upper(Str::random(10)),
    ]);
    $amount = (int) floor((float) $credit->amount * 0.6);

    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => [match (true) {
        $round % 2 === 0 && $i === $processes - 1 => ['op' => 'cancelnote', 'target' => 'nota', 'note' => $note->id, 'delay_ms' => 2],
        $i % 3 === 0 => ['op' => 'apply', 'target' => 'T1', 'credit' => $credit->id, 'invoice' => $targets[0]->id, 'amount' => $amount],
        $i % 3 === 1 => ['op' => 'apply', 'target' => 'T2', 'credit' => $credit->id, 'invoice' => $targets[1]->id, 'amount' => $amount],
        default => ['op' => 'refund', 'target' => 'saldo', 'credit' => $credit->id, 'account' => $account->id, 'amount' => $amount],
    }])->all();

    $summary = classify(launch($database, $ops), [
        'apply' => ['CLIENT_CREDIT_EXCEEDS_AVAILABLE', 'CLIENT_CREDIT_NOT_AVAILABLE'],
        'refund' => ['CLIENT_CREDIT_EXCEEDS_AVAILABLE', 'CLIENT_CREDIT_NOT_AVAILABLE'],
        'cancelnote' => ['CREDIT_NOTE_CREDIT_USED'],
    ]);
    $failures = $summary['failures'];

    $credit = ClientCredit::with(['applications', 'refunds'])->findOrFail($credit->id);
    $applied = (int) $credit->applications->where('status', PaymentStatus::REGISTERED)->sum(fn ($a) => (int) $a->amount);
    $refunded = (int) $credit->refunds->filter(fn (ClientRefund $r) => $r->status->holdsCredit())->sum(fn (ClientRefund $r) => (int) $r->amount);
    $wins = ($summary['ok']['apply T1'] ?? 0) + ($summary['ok']['apply T2'] ?? 0) + ($summary['ok']['refund saldo'] ?? 0);

    $applied + $refunded <= (int) $credit->amount || $failures[] = "Aplicado {$applied} más devuelto {$refunded} supera el saldo {$credit->amount}.";
    $wins <= 1 || $failures[] = "Se aceptaron {$wins} usos del mismo saldo, cada uno por más de la mitad.";
    $applied + $refunded === $wins * $amount || $failures[] = "Lo guardado ({$applied} + {$refunded}) no coincide con lo aceptado ({$wins}).";
    bccomp($credit->available(), '0', 2) >= 0 || $failures[] = "El disponible quedó negativo: {$credit->available()}.";

    $cancelled = ($summary['ok']['cancelnote nota'] ?? 0) === 1;
    if ($cancelled) {
        $credit->status->value === 'cancelled' || $failures[] = 'Se anuló la nota y su saldo a favor sigue vigente.';
        $wins === 0 || $failures[] = 'Se anuló la nota con su saldo a favor ya usado.';
    } elseif ($round % 2 === 0) {
        $wins === 1 || $failures[] = 'La nota no se anuló y ningún uso ganó.';
    }

    foreach ($targets as $i => $target) {
        bccomp((string) $target->refresh()->balance(), '0', 2) >= 0 || $failures[] = 'La factura T'.($i + 1).' quedó con saldo negativo.';
    }
    bccomp((string) $source->refresh()->balance(), '0', 2) >= 0 || $failures[] = 'La factura de origen quedó con saldo negativo.';

    $report = sprintf('saldo %s de %s, usos %d, nota %s, códigos: %s', $credit->code, $credit->amount, $wins, $cancelled ? 'anulada' : 'vigente', json_encode($summary['codes']));

    return $failures;
};

/**
 * Una OT completada del flujo particular (sin reparto) para facturar en cada ronda: se borran sus borradores de la factura
 * final y, a nivel de base, se dejan anulados los anticipos y las finales de rondas anteriores (solo en la demo).
 */
function advanceWorkOrder(User $cashier): WorkOrder
{
    static $workOrderId = null;

    $workOrderId ??= WorkOrder::where('status', 'completed')->whereHas('closing')->orderBy('id')->get()
        ->first(fn (WorkOrder $workOrder) => ! app(OwnerShareService::class)->requiresAllocation($workOrder)
            && $workOrder->reception?->client?->document_number !== null)?->id
        ?? fail('La demo no tiene una OT completada del flujo particular.');

    DB::table('invoices')->where('work_order_id', $workOrderId)->whereIn('status', ['draft', 'issued'])
        ->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => 'Limpieza de la prueba de concurrencia (COB-08)']);

    return WorkOrder::findOrFail($workOrderId);
}

$scenarios['anticipo'] = function (int $round) use ($database, $processes, $cashier, &$report): array {
    $workOrder = advanceWorkOrder($cashier);
    $draft = app(AdvanceInvoiceService::class)->create($workOrder, ['client_id' => $workOrder->reception->client_id, 'amount' => 50000], $cashier);
    $advance = app(InvoiceService::class)->issue($draft, stampId(), $cashier);

    // Generar la final compite con notas de crédito sobre el anticipo y, en las rondas impares, con su anulación.
    $ops = collect(range(0, $processes - 1))->map(fn (int $i) => [match (true) {
        $round % 2 === 1 && $i === $processes - 1 => ['op' => 'canceladv', 'target' => 'anticipo', 'invoice' => $advance->id, 'delay_ms' => 1],
        $i % 2 === 0 => ['op' => 'final', 'target' => 'OT', 'work_order' => $workOrder->id, 'delay_ms' => $round % 4 === 1 ? 40 + $i : $i],
        default => ['op' => 'creditadv', 'target' => 'anticipo', 'invoice' => $advance->id, 'amount' => 1000, 'number' => sprintf('001-008-%07d', random_int(1, 9999999)), 'delay_ms' => $round % 4 === 1 ? 40 + $i : $i],
    }])->all();

    $summary = classify(launch($database, $ops), [
        'final' => ['WORK_ORDER_ALREADY_INVOICED'],
        'creditadv' => ['ADVANCE_ALREADY_DEDUCTED', 'INVOICE_NOT_CREDITABLE'],
        'canceladv' => ['ADVANCE_ALREADY_DEDUCTED', 'INVOICE_HAS_CREDIT_NOTES'],
    ]);
    $failures = $summary['failures'];

    $advance->refresh();
    $finals = Invoice::where('work_order_id', $workOrder->id)->where('kind', InvoiceKind::STANDARD->value)->whereIn('status', InvoiceStatus::currentStatuses())->get();
    $finals->count() === 1 || $failures[] = "La OT quedó con {$finals->count()} facturas finales vigentes.";
    $final = $finals->first();
    $lines = $final ? InvoiceItem::where('invoice_id', $final->id)->whereNotNull('advance_invoice_id')->get() : collect();
    $credited = (int) $advance->creditNotes()->where('status', 'registered')->sum('total');
    $cancelled = $advance->status === InvoiceStatus::CANCELLED;

    if ($cancelled) {
        $lines->isEmpty() || $failures[] = 'Se anuló el anticipo y la factura final lo descuenta.';
    } elseif ($final !== null) {
        $expected = (int) $advance->total - $credited;
        $deducted = -(int) $lines->sum('total');
        $deducted === $expected || $failures[] = "La final descuenta {$deducted} y el anticipo, con sus notas, vale {$expected}.";
    }

    $report = sprintf('anticipo %s, notas %d, %s, códigos: %s', $advance->number, $credited, $cancelled ? 'anulado' : 'vigente', json_encode($summary['codes']));

    return $failures;
};

/**
 * Las invariantes del reparto (SIN-05) sobre todo el taller, después de cada ronda.
 *
 * @return list<string>
 */
function integrityFailures(): array
{
    return array_map(
        fn (array $f) => "{$f['invariant']} ({$f['claim']}, {$f['work_order']}): {$f['detail']}",
        app(AllocationIntegrityService::class)->findings()
    );
}

$allFailures = 0;

foreach ($selected as $name) {
    for ($round = 1; $round <= $rounds; $round++) {
        $report = '';
        $started = microtime(true);
        $waits = lockWaits();
        $failures = [...$scenarios[$name]($round), ...integrityFailures()];
        $allFailures += count($failures);

        printf('%-12s ronda %d: %s (%.1f s, %d esperas de bloqueo) — %s%s', $name, $round, $failures ? 'FALLA' : 'ok', microtime(true) - $started, lockWaits() - $waits, $report, PHP_EOL);

        foreach (array_slice($failures, 0, 10) as $failure) {
            echo "    {$failure}".PHP_EOL;
        }
    }
}

echo $allFailures === 0 ? 'OK'.PHP_EOL : "FALLA: {$allFailures} problemas".PHP_EOL;

exit($allFailures === 0 ? 0 : 1);
