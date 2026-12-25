<?php

/**
 * Prueba manual de volumen de los reportes de saldos (VAL-06, riesgo R-5 del plan FCS), contra MySQL. No está en la suite:
 * carga decenas de miles de facturas y mide tiempos, que dependen de la máquina.
 *
 *   php -d variables_order=EGPCS tests/Manual/receivables_volume.php <base del taller> <facturas> [repeticiones] [filtro]
 *
 * <facturas> es el total que tiene que quedar cargado (de 1000 en 1000): si la base ya tiene menos, agrega las que faltan. Así
 * los escalones se corren sobre la misma base: 5000, 15000 y 50000. Después mide y muestra una tabla; con [filtro], solo los endpoints
 * cuyo nombre lo contiene.
 *
 * Escribe en la base con inserciones directas (es carga, no pasa por los servicios ni es un seeder): solo corre sobre un
 * taller de demostración (`is_demo`) con base propia, nunca sobre `synctaller`. Preparación: la de `billing_concurrency.php`, con
 * bases y LARAVEL_STORAGE_PATH temporales, que se borran al terminar.
 *
 * Datos: 600 facturas por mes hacia atrás desde hoy (el volumen alarga la historia, no el mes en curso), una OT completada por
 * factura y un cliente cada 10 facturas. El 30 % es de 30 aseguradoras (una concentra la cuarta parte), con su siniestro y su
 * reparto; un cliente concentra el 1 %. Queda pendiente el 40 % de los últimos 90 días y un 1 % de todo lo anterior. Los siniestros del
 * último mes están abiertos, y todos tienen presupuesto con una línea de la aseguradora y otra del dueño, autorización, aceptación y
 * reparto facturado (R-5, entrega 2). No carga líneas de OT ni de las facturas sin siniestro: solo las leen los bloques del tablero
 * ajenos a los saldos.
 *
 * Mide cada endpoint en un proceso propio, con la autenticación y los permisos reales: el tiempo de la segunda petición del
 * proceso (la primera, GET /api/me, carga el framework), la memoria pico y las consultas. Informa la mediana. Sale con 1
 * si algún endpoint supera su umbral (P-6 de la Fase 6; el PDF, P-2 del diseño de R-5) o si los totales no coinciden con los calculados en SQL.
 */

use App\Models\Tenant;
use App\Models\User;
use App\Multitenancy\TenantRuntime;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

// Los ids cargados son BASE_ID + n: no chocan con los de la demo y las claves foráneas salen de n.
const BASE_ID = 1_000_000;
const INSURER_CLIENT_ID = 2_000_000;
const INSURERS = 30;
const CHUNK = 1000;
const MAX_SECONDS = 3.0;
const MAX_MEGABYTES = 128.0;
// El PDF tiene su propio umbral (P-2 del diseño de R-5): dibujar la tabla cuesta más que calcularla.
const MAX_PDF_SECONDS = 10.0;
const MAX_PDF_MEGABYTES = 200.0;

function fail(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

/**
 * Activa el taller de la base indicada. Solo uno de demostración: el script escribe miles de documentos.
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
        fail("El taller #{$tenant->id} no es de demostración: la prueba escribe miles de documentos.");
    }

    $tenant->makeCurrent();
    app(TenantRuntime::class)->ensureReady();

    return $tenant;
}

// ---------------------------------------------------------------------------------------------------------------------
// Proceso hijo: mide un endpoint
// ---------------------------------------------------------------------------------------------------------------------

if (($argv[1] ?? null) === '--child') {
    [, , $host, $path] = $argv;
    $token = getenv('VOLUME_TOKEN');
    $get = function (string $path) use ($app, $host, $token) {
        $request = Request::create("http://{$host}/api/{$path}", 'GET', server: [
            'HTTP_AUTHORIZATION' => "Bearer {$token}",
            'HTTP_ACCEPT' => 'application/json',
        ]);

        return $app->make(HttpKernel::class)->handle($request);
    };

    $warmUp = $get('me');

    if ($warmUp->getStatusCode() !== 200) {
        fail("GET /api/me respondió {$warmUp->getStatusCode()}: {$warmUp->getContent()}");
    }

    $queries = 0;
    $queryMs = 0.0;
    DB::listen(function ($query) use (&$queries, &$queryMs) {
        $queries++;
        $queryMs += $query->time;
    });
    gc_collect_cycles();
    memory_reset_peak_usage();
    $start = hrtime(true);
    $response = $get($path);
    $seconds = (hrtime(true) - $start) / 1e9;
    $peak = memory_get_peak_usage(true) / 1048576;
    $body = $response->getContent();

    echo json_encode([
        'status' => $response->getStatusCode(),
        'seconds' => $seconds,
        'megabytes' => $peak,
        'queries' => $queries,
        'query_seconds' => $queryMs / 1000,
        'bytes' => strlen((string) $body),
        'totals' => json_decode((string) $body, true)['data']['totals'] ?? null,
    ]);
    exit(0);
}

// ---------------------------------------------------------------------------------------------------------------------
// Proceso principal: carga
// ---------------------------------------------------------------------------------------------------------------------

$database = $argv[1] ?? fail('Uso: php tests/Manual/receivables_volume.php <base del taller> <facturas> [repeticiones] [filtro]');
$target = (int) ($argv[2] ?? 0);
$repeat = max(1, (int) ($argv[3] ?? 3));
$filter = $argv[4] ?? '';

if ($target < CHUNK || $target > 900_000 || $target % CHUNK !== 0) {
    fail('Las facturas van de 1000 a 900000, de 1000 en 1000.');
}

$tenant = activateTenant($database);

/**
 * INSERT … SELECT de los n entre $from y $to que cumplen $where: copia la fila $template y reemplaza las columnas de $set, que son
 * expresiones SQL sobre n.
 *
 * @param  array<string, mixed>  $template
 * @param  array<string, string>  $set
 */
function load(string $table, array $template, array $set, int $from, int $to, string $where = '1 = 1'): void
{
    // Las columnas generadas no se insertan.
    static $columns = [];
    $columns[$table] ??= array_column(DB::select(
        "SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND extra NOT LIKE '%GENERATED%'",
        [$table]
    ), 'name');

    $select = [];

    foreach ($columns[$table] as $column) {
        $value = $template[$column] ?? null;
        $select["`{$column}`"] = $set[$column] ?? ($value === null ? 'NULL' : DB::getPdo()->quote((string) $value));
    }

    DB::statement("INSERT INTO `{$table}` (".implode(', ', array_keys($select)).')
        WITH RECURSIVE seq AS (SELECT '.$from.' AS n UNION ALL SELECT n + 1 FROM seq WHERE n < '.$to.')
        SELECT '.implode(', ', $select)." FROM seq WHERE {$where}");
}

$row = fn (string $table, array $where = []): array => (array) (DB::table($table)->where($where)->orderBy('id')->first()
    ?? fail("La demo no tiene una fila de {$table} para usar de molde."));

DB::statement('SET SESSION cte_max_recursion_depth = '.(CHUNK + 1));
$loaded = max(0, (int) DB::table('invoices')->where('id', '>', BASE_ID)->max('id') - BASE_ID);
$started = hrtime(true);

if ($loaded === 0) {
    $client = [...$row('clients', ['id' => $row('insurers')['client_id']]), 'notifications_enabled' => 0];
    DB::transaction(function () use ($client, $row) {
        load('clients', $client, [
            'id' => (string) INSURER_CLIENT_ID.' + n',
            'document_number' => "CONCAT('VOL-A', n)",
            'email' => "CONCAT('volumen.aseguradora', n, '@example.test')",
            'business_name' => "CONCAT('Aseguradora de volumen ', n)",
        ], 1, INSURERS);
        load('insurers', $row('insurers'), [
            'id' => BASE_ID.' + n', 'client_id' => INSURER_CLIENT_ID.' + n', 'code' => "CONCAT('VOL-', n)",
        ], 1, INSURERS);
    });
}

// La fila n es la factura más nueva cuanto menor es n: 20 por día hacia atrás.
$day = 'DATE_SUB(CURDATE(), INTERVAL FLOOR((n - 1) / 20) DAY)';
$moment = "TIMESTAMP({$day}, '10:00:00')";
$id = BASE_ID.' + n';
$isInsurer = 'n % 10 < 3';
$insurer = '(CASE WHEN FLOOR(n / 10) % 4 = 0 THEN 1 ELSE 2 + FLOOR(n / 10) % '.(INSURERS - 1).' END)';
// n % 200 = 45 recibe el saldo a favor de la factura anterior: mismo cliente.
$clients = intdiv($target, 10);
$owner = '('.BASE_ID." + 1 + (CASE WHEN n % 100 = 54 THEN 0 ELSE ((n - (n % 200 = 45)) * 7919) % {$clients} END))";
$total = '(500000 + (n * 7919 % 200) * 10000)';
$vat = "ROUND({$total} / 11)";
$withheld = "(CASE WHEN {$isInsurer} THEN ROUND({$vat} * 0.3) ELSE 0 END)";
$credited = '(CASE WHEN n % 100 = 33 THEN 100000 ELSE 0 END)';
$applied = '(CASE WHEN n % 200 = 45 THEN 50000 ELSE 0 END)';
$pending = '((n <= 1800 AND n % 5 < 2) OR n % 100 = 7)';
$due = "({$total} - {$withheld} - {$credited} - {$applied})";
// Pagada: el 25 % en dos cobros. Pendiente: una de cada tres con un cobro parcial del 30 %.
$first = "(CASE WHEN {$pending} THEN ROUND({$total} * 0.3) WHEN n % 4 = 0 THEN ROUND({$due} * 0.4) ELSE {$due} END)";
// Sin IVA: lo que se presupuesta, autoriza, reparte y factura a la aseguradora. Una de cada siete se autoriza a la mitad, y una de cada
// cincuenta queda sin facturar en su reparto.
$base = "({$total} - {$vat})";
$partial = 'n % 7 = 0';
$timestamps = ['created_at' => $moment, 'updated_at' => $moment];

$invoice = $row('invoices', ['status' => 'issued', 'kind' => 'standard', 'allocation_id' => null]);
$payment = [...$row('payments', ['status' => 'registered']), 'method' => 'transfer', 'reference' => 'VAL-06', 'bank' => 'Banco de prueba', 'amount_received' => null, 'change_amount' => null, 'receipt_sequence' => null, 'receipt_number' => null, 'cash_session_id' => null];
$user = $invoice['issued_by'];
$workOrder = $row('work_orders', ['status' => 'completed']);
$templates = [
    'client' => [...$row('clients', ['kind' => 'person']), 'notifications_enabled' => 0],
    'vehicle' => $row('vehicles'),
    'reception' => [...$row('receptions', ['status' => 'delivered'])],
    'budget' => $row('budgets', ['status' => 'approved', 'kind' => 'initial']),
    'closing' => $row('work_order_closings'),
    'claim' => [...$row('claims', ['status' => 'closed'])],
    'allocation' => $row('work_order_allocations', ['status' => 'confirmed']),
    'note' => $row('invoice_credit_notes', ['status' => 'registered']),
    'withholding' => $row('invoice_withholdings', ['status' => 'registered']),
    'budgetItem' => [...$row('budget_items', ['responsibility' => 'insurer']), 'part_id' => null, 'service_id' => null],
    'authorization' => [...$row('insurer_authorizations', ['status' => 'current']), 'valid_until' => null],
    'authorizationItem' => $row('insurer_authorization_items'),
    'acceptance' => [...$row('budget_client_acceptances', ['kind' => 'approval']), 'insurer_authorization_id' => null],
    'allocationLine' => [...$row('work_order_allocation_lines', ['portion_type' => 'insurer_covered']), 'internal_exception_id' => null],
    'invoiceItem' => $row('invoice_items'),
];

$loadedClients = max(0, (int) DB::table('clients')->whereBetween('id', [BASE_ID + 1, INSURER_CLIENT_ID])->max('id') - BASE_ID);

for ($from = $loadedClients + 1; $from <= $clients; $from += CHUNK) {
    $to = min($from + CHUNK - 1, $clients);
    DB::transaction(function () use ($templates, $from, $to, $id) {
        load('clients', $templates['client'], [
            'id' => $id,
            'document_number' => "CONCAT('VOL-', n)",
            'email' => "CONCAT('volumen', n, '@example.test')",
            'last_name' => "CONCAT('Volumen ', n)",
        ], $from, $to);
        load('vehicles', [...$templates['vehicle'], 'chassis' => null], ['id' => $id, 'client_id' => $id, 'plate' => "CONCAT('VOL', n)"], $from, $to);
    });
}

for ($from = $loaded + 1; $from <= $target; $from += CHUNK) {
    $to = $from + CHUNK - 1;
    DB::transaction(function () use (
        $templates, $invoice, $payment, $workOrder, $user, $from, $to, $id, $day, $moment, $isInsurer, $insurer, $owner, $total, $vat,
        $withheld, $pending, $due, $first, $base, $partial, $timestamps
    ) {
        load('receptions', $templates['reception'], ['id' => $id, 'client_id' => $owner, 'vehicle_id' => $owner, 'reception_date' => $day, ...$timestamps], $from, $to);
        load('budgets', $templates['budget'], ['id' => $id, 'reception_id' => $id, 'code' => "CONCAT('VOL-', n)", 'approved_at' => $moment, 'insurer_sent_at' => "(CASE WHEN {$isInsurer} THEN DATE_SUB({$day}, INTERVAL n % 9 DAY) END)", ...$timestamps], $from, $to);
        load('work_orders', $workOrder, ['id' => $id, 'reception_id' => $id, 'budget_id' => $id, 'code' => "CONCAT('VOL-', n)", 'started_at' => $moment, 'completed_at' => $moment, ...$timestamps], $from, $to);
        load('work_order_closings', $templates['closing'], ['id' => $id, 'work_order_id' => $id, 'closed_at' => $moment, ...$timestamps], $from, $to);
        load('claims', [...$templates['claim'], 'insured_client_id' => null], [
            'id' => $id, 'code' => "CONCAT('VOL-', n)", 'reception_id' => $id, 'insurer_id' => BASE_ID." + {$insurer}",
            'claim_number' => "CONCAT('VOL-', n)", 'loss_date' => $day, 'status' => "(CASE WHEN n <= 600 THEN 'open' ELSE 'closed' END)",
            'closed_at' => "(CASE WHEN n > 600 THEN {$moment} END)", ...$timestamps,
        ], $from, $to, $isInsurer);
        load('budget_items', $templates['budgetItem'], ['id' => $id, 'budget_id' => $id, 'quantity' => '1', 'unit_price' => $base, 'total' => $base, ...$timestamps], $from, $to, $isInsurer);
        load('budget_items', [...$templates['budgetItem'], 'responsibility' => 'owner'], ['id' => '5000000 + n', 'budget_id' => $id, 'quantity' => '1', 'unit_price' => '100000', 'total' => '100000', ...$timestamps], $from, $to, $isInsurer);
        load('insurer_authorizations', [...$templates['authorization'], 'version' => 1], [
            'id' => $id, 'budget_id' => $id, 'claim_id' => $id, 'decided_at' => $day, 'authorized_total' => "(CASE WHEN {$partial} THEN {$base} / 2 ELSE {$base} END)", ...$timestamps,
        ], $from, $to, $isInsurer);
        load('insurer_authorization_items', $templates['authorizationItem'], [
            'id' => $id, 'insurer_authorization_id' => $id, 'budget_item_id' => $id, 'budgeted_total' => $base,
            'rejection_reason' => "(CASE WHEN {$partial} THEN 'price_adjusted' END)", 'decision' => "(CASE WHEN {$partial} THEN 'partial' ELSE 'authorized' END)", 'authorized_total' => "(CASE WHEN {$partial} THEN {$base} / 2 ELSE {$base} END)", ...$timestamps,
        ], $from, $to, $isInsurer);
        load('budget_client_acceptances', $templates['acceptance'], ['id' => $id, 'budget_id' => $id, 'decided_at' => $moment, 'owner_amount' => '100000', ...$timestamps], $from, $to, $isInsurer);
        load('work_order_allocations', [...$templates['allocation'], 'version' => 1, 'superseded_by_id' => null, 'superseded_at' => null], [
            'id' => $id, 'work_order_id' => $id, 'work_order_closing_id' => $id, 'claim_id' => $id, 'sale_total' => $total, 'confirmed_at' => $moment, ...$timestamps,
        ], $from, $to, $isInsurer);
        load('invoices', $invoice, [
            'id' => $id, 'work_order_id' => $id,
            'allocation_id' => "(CASE WHEN {$isInsurer} THEN {$id} END)",
            'client_id' => "(CASE WHEN {$isInsurer} THEN ".INSURER_CLIENT_ID." + {$insurer} ELSE {$owner} END)",
            'number' => "CONCAT('009-001-', LPAD(n, 7, '0'))",
            'condition' => "(CASE WHEN {$isInsurer} OR n % 10 BETWEEN 5 AND 7 THEN 'credit' ELSE 'cash' END)",
            'due_date' => "(CASE WHEN {$isInsurer} OR n % 10 BETWEEN 5 AND 7 THEN DATE_ADD({$day}, INTERVAL 30 DAY) END)",
            'total_exempt' => '0', 'total_5' => '0', 'iva_5' => '0', 'discount_total' => '0',
            'total_10' => $total, 'iva_10' => $vat, 'total' => $total,
            'issue_date' => $day, 'issued_at' => $moment, ...$timestamps,
        ], $from, $to);
        load('work_order_allocation_lines', $templates['allocationLine'], [
            'id' => $id, 'work_order_allocation_id' => $id, 'budget_item_id' => $id, 'client_id' => INSURER_CLIENT_ID." + {$insurer}", 'insurer_authorization_item_id' => $id, 'amount' => $base, ...$timestamps,
        ], $from, $to, $isInsurer);
        load('invoice_items', $templates['invoiceItem'], [
            'id' => $id, 'invoice_id' => $id, 'allocation_line_id' => $id, 'quantity' => '1', 'unit_price' => $total, 'base_total' => $base, 'total' => $total, ...$timestamps,
        ], $from, $to, "{$isInsurer} AND n % 50 <> 11");
        load('invoice_withholdings', $templates['withholding'], [
            'id' => $id, 'invoice_id' => $id, 'tax' => "'vat'", 'amount' => $withheld, 'certificate_number' => "CONCAT('VOL-', n)", 'withholding_date' => $day, ...$timestamps,
        ], $from, $to, $isInsurer);
        $note = [
            'id' => $id, 'invoice_id' => $id, 'number' => "CONCAT('009-002-', LPAD(n, 7, '0'))", 'issue_date' => $day,
            'total' => '100000', 'total_exempt' => '0', 'total_5' => '0', 'iva_5' => '0', 'total_10' => '100000', 'iva_10' => '9091', ...$timestamps,
        ];
        load('invoice_credit_notes', $templates['note'], $note, $from, $to, 'n % 100 = 33 OR n % 200 = 44');
        load('client_credits', ['origin' => 'credit_note', 'status' => 'registered', 'created_by' => $user, 'amount' => 100000, 'written_off_amount' => 0], [
            'id' => $id, 'code' => "CONCAT('VOL-', n)", 'client_id' => $owner, 'invoice_credit_note_id' => $id, 'source_invoice_id' => $id, 'credit_date' => $day, ...$timestamps,
        ], $from, $to, 'n % 200 = 44');
        load('client_credit_applications', ['status' => 'registered', 'created_by' => $user, 'amount' => 50000], [
            'id' => $id, 'code' => "CONCAT('VOL-', n)", 'client_credit_id' => $id.' - 1', 'invoice_id' => $id, 'application_date' => $day, ...$timestamps,
        ], $from, $to, 'n % 200 = 45');
        // El segundo cobro va en otro rango de ids.
        load('payments', $payment, ['id' => $id, 'invoice_id' => $id, 'amount' => $first, 'payment_date' => $day, ...$timestamps], $from, $to, "NOT {$pending} OR n % 3 = 0");
        load('payments', $payment, ['id' => '5000000 + n', 'invoice_id' => $id, 'amount' => "{$due} - {$first}", 'payment_date' => $day, ...$timestamps], $from, $to, "NOT {$pending} AND n % 4 = 0");
    });
}

if ($loaded < $target) {
    // Sin estadísticas al día, MySQL puede elegir un mal plan justo después de la carga.
    foreach (['clients', 'invoices', 'payments', 'invoice_credit_notes', 'invoice_withholdings', 'client_credits', 'client_credit_applications', 'claims', 'work_order_allocations', 'work_orders', 'receptions', 'budgets', 'budget_items', 'insurer_authorizations', 'insurer_authorization_items', 'budget_client_acceptances', 'work_order_allocation_lines', 'invoice_items'] as $table) {
        DB::select("ANALYZE TABLE `{$table}`");
    }
}

$loadSeconds = (hrtime(true) - $started) / 1e9;

// Los saldos calculados en SQL, para comprobar que el reporte medido lee bien lo cargado.
$expected = DB::selectOne("SELECT SUM(balance > 0) AS invoices_count, SUM(IF(balance > 0, balance, 0)) AS balance, SUM(balance < 0) AS negative FROM (
    SELECT i.total
        - (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = i.id AND status = 'registered')
        - (SELECT COALESCE(SUM(total), 0) FROM invoice_credit_notes WHERE invoice_id = i.id AND status = 'registered')
        - (SELECT COALESCE(SUM(amount), 0) FROM invoice_withholdings WHERE invoice_id = i.id AND status = 'registered')
        - (SELECT COALESCE(SUM(amount), 0) FROM client_credit_applications WHERE invoice_id = i.id AND status = 'registered')
        + (SELECT COALESCE(SUM(amount), 0) FROM client_credits WHERE source_invoice_id = i.id AND status = 'registered') AS balance
    FROM invoices i WHERE i.status = 'issued') AS balances");

// El cliente y la aseguradora que se miden tienen que concentrar facturas: si no, sus estados de cuenta no prueban nada.
$bigClientInvoices = DB::table('invoices')->where('client_id', BASE_ID + 1)->count();
$bigInsurerInvoices = DB::table('invoices')->where('client_id', INSURER_CLIENT_ID + 1)->count();

if ($bigClientInvoices < $target / 100 || $bigInsurerInvoices < $target / 20) {
    fail("La carga no concentró facturas: {$bigClientInvoices} del cliente y {$bigInsurerInvoices} de la aseguradora medidos.");
}

$count = fn (string $table) => number_format(DB::table($table)->count(), 0, ',', '.');
echo "Taller #{$tenant->id} ({$database}), MySQL ".DB::selectOne('SELECT VERSION() AS v')->v.', PHP '.PHP_VERSION.PHP_EOL;
echo "Facturas {$count('invoices')}, clientes {$count('clients')}, cobros {$count('payments')}, siniestros {$count('claims')}; con saldo {$expected->invoices_count}; {$bigClientInvoices} del cliente y {$bigInsurerInvoices} de la aseguradora medidos. Carga: ".round($loadSeconds, 1).' s'.PHP_EOL.PHP_EOL;

// ---------------------------------------------------------------------------------------------------------------------
// Mediciones: de a una, para que no compitan entre sí
// ---------------------------------------------------------------------------------------------------------------------

$admin = User::role('administrador')->orderBy('id')->first() ?? fail('La demo no tiene un administrador.');
$token = $admin->createToken('val-06');
$bigClient = BASE_ID + 1;
$bigInsurer = BASE_ID + 1;
// Los PDF de los estados de cuenta, con un período cerca de las 250 filas que admiten.
$since = fn (string $interval) => now()->sub($interval)->toDateString();
$endpoints = [
    'Cuentas por cobrar (JSON)' => 'reports/receivables',
    'Cuentas por cobrar (CSV)' => 'reports/receivables?format=csv',
    'Cuentas por cobrar (PDF)' => 'reports/receivables?format=pdf',
    'Estado de cuenta del cliente' => "clients/{$bigClient}/statement",
    'Estado de cuenta de aseguradora' => "insurers/{$bigInsurer}/statement",
    'Clientes' => 'reports/clients',
    'Reporte de siniestros (mes)' => 'reports/claims',
    'Reporte de aseguradoras (mes)' => 'reports/insurers',
    'Tablero' => 'dashboard',
    'Reporte de siniestros (PDF, trimestre)' => "reports/claims?format=pdf&date_from={$since('3 months')}",
    'Reporte de aseguradoras (PDF)' => 'reports/insurers?format=pdf',
    'Estado de cuenta del cliente (PDF)' => "clients/{$bigClient}/statement?format=pdf&date_from={$since('15 months')}",
    'Estado de cuenta de aseguradora (PDF)' => "insurers/{$bigInsurer}/statement?format=pdf&date_from={$since('15 days')}",
];
$endpoints = array_filter($endpoints, fn (string $name) => $filter === '' || mb_stripos($name, $filter) !== false, ARRAY_FILTER_USE_KEY) ?: fail('Ningún endpoint coincide con el filtro.');
$failures = 0;

if ((int) $expected->negative !== 0) {
    echo "FALLA: {$expected->negative} facturas con saldo negativo: los datos cargados no son válidos.".PHP_EOL;
    $failures++;
}

/**
 * @return array<string, mixed>
 */
function measure(string $host, string $path, string $token): array
{
    $process = proc_open(
        [PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'memory_limit=4G', __FILE__, '--child', $host, $path],
        [1 => ['pipe', 'w'], 2 => STDERR],
        $pipes,
        null,
        [...getenv(), 'VOLUME_TOKEN' => $token]
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    return json_decode($output, true) ?? fail("La medición de {$path} no terminó: ".substr($output, 0, 500));
}

try {
    echo '| Endpoint | Segundos | En consultas | Memoria (MB) | Consultas | Respuesta (KB) | Umbral |'.PHP_EOL.'|---|---|---|---|---|---|---|'.PHP_EOL;

    foreach ($endpoints as $name => $path) {
        $runs = [];

        do {
            $runs[] = $run = measure($tenant->domain, $path, $token->plainTextToken);

            if ($run['status'] !== 200) {
                fail("{$path} respondió {$run['status']}.");
            }
            // Pasado el triple del umbral, repetir no cambia la conclusión.
        } while (count($runs) < $repeat && $run['seconds'] < 3 * MAX_SECONDS);

        usort($runs, fn (array $a, array $b) => $a['seconds'] <=> $b['seconds']);
        $median = $runs[intdiv(count($runs), 2)];
        [$maxSeconds, $maxMegabytes] = str_contains($path, 'format=pdf') ? [MAX_PDF_SECONDS, MAX_PDF_MEGABYTES] : [MAX_SECONDS, MAX_MEGABYTES];
        $passes = $median['seconds'] < $maxSeconds && $median['megabytes'] < $maxMegabytes;
        $failures += $passes ? 0 : 1;
        printf("| %s | %.2f | %.2f | %.0f | %d | %d | %s |\n", $name, $median['seconds'], $median['query_seconds'], $median['megabytes'], $median['queries'], $median['bytes'] / 1024, $passes ? 'cumple' : 'NO CUMPLE');

        if ($path === 'reports/receivables' && ((int) $median['totals']['invoices_count'] !== (int) $expected->invoices_count
            || bccomp((string) $median['totals']['balance'], (string) $expected->balance, 2) !== 0)) {
            echo "FALLA: el reporte suma {$median['totals']['balance']} y SQL {$expected->balance}.".PHP_EOL;
            $failures++;
        }
    }
} finally {
    $token->accessToken->delete();
}

echo PHP_EOL.'Umbral: menos de '.MAX_SECONDS.' s y de '.MAX_MEGABYTES.' MB; el PDF, '.MAX_PDF_SECONDS.' s y '.MAX_PDF_MEGABYTES.' MB. '.($failures === 0 ? 'Todo cumple.' : "{$failures} sin cumplir.").PHP_EOL;
exit($failures === 0 ? 0 : 1);
