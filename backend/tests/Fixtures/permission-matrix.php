<?php

/**
 * La matriz de permisos financieros y de siniestros (SEG-01, docs/matriz-permisos.md) como dato, para VAL-03
 * (docs/diseno-val.md). Transcribe las secciones 1 y 3 con los cambios de SEG-02 aplicados: por permiso, los roles del
 * taller que lo reciben. El administrador no figura: recibe todo por `Gate::before`. Si cambia la matriz, cambian el
 * documento y este archivo en la misma rama; `EndpointPermissionTest` exige que los roles sembrados coincidan.
 *
 * Roles: recepcionista, jefe-taller, cajero, deposito y mechanic.
 *
 * @return array<string, list<string>>
 */
$rec = 'recepcionista';
$jefe = 'jefe-taller';
$caj = 'cajero';
$dep = 'deposito';
$mec = 'mechanic';

$rows = [
    // 1. Facturación y cobros
    [['invoice-stamps.index'], [$caj]],
    [['invoice-stamps.store', 'invoice-stamps.update'], []],
    [['invoices.index', 'invoices.show'], [$rec, $caj]],
    [['invoices.store', 'invoices.update', 'invoices.issue', 'invoices.destroy'], [$caj]],
    [['invoices.cancel'], []],
    [['invoice-credit-notes.store'], [$caj]],
    [['invoice-credit-notes.cancel'], []],
    [['invoice-withholdings.store'], [$caj]],
    [['invoice-withholdings.cancel'], []],
    [['payments.index', 'payments.show', 'payments.store', 'payments.summary'], [$caj]],
    [['payments.cancel'], []],
    [['reports.sales', 'reports.clients', 'reports.receivables', 'reports.claims'], [$caj]],
    [['reports.profitability', 'work-orders.view-economics'], []],
    [['client-notifications.index', 'client-notifications.show', 'client-notifications.resend'], [$rec, $caj]],

    // 1. Compras y proveedores
    [['purchases.index', 'purchases.show'], [$jefe, $caj, $dep]],
    [['purchases.store', 'purchases.update', 'purchases.destroy', 'purchases.receive'], [$dep]],
    [['purchases.cancel'], []],
    [['supplier-payments.index', 'supplier-payments.show', 'accounts-payable.view'], [$jefe, $caj, $dep]],
    [['supplier-payments.store', 'supplier-payments.summary'], [$caj]],
    [['supplier-payments.cancel'], []],

    // 1. Siniestros y aseguradoras
    [['insurers.index', 'insurers.show'], [$rec, $jefe, $caj]],
    [['insurers.store', 'insurers.update', 'insurers.destroy', 'insurers.change-status'], [$rec]],
    [['claims.index', 'claims.show'], [$rec, $jefe, $caj]],
    [['claims.store', 'claims.update', 'claims.cancel'], [$rec, $jefe]],
    [['claim-documents.index', 'claim-documents.download'], [$rec, $jefe, $caj]],
    [['claim-documents.store'], [$rec, $jefe]],
    [['claim-documents.destroy'], []],
    [['insurer-authorizations.index', 'insurer-authorizations.show'], [$rec, $jefe, $caj]],
    [['insurer-authorizations.store'], [$rec, $jefe]],
    [['work-order-allocations.index', 'work-order-allocations.show'], [$rec, $jefe, $caj]],
    [['work-order-allocations.store', 'work-order-allocations.update', 'work-order-allocations.destroy', 'work-order-allocations.confirm'], [$caj]],
    [['internal-exceptions.index', 'internal-exceptions.show'], [$jefe, $caj]],
    [['internal-exceptions.grant'], [$jefe]],

    // 1. Otros financieros
    [['vehicle-deliveries.index', 'vehicle-deliveries.show'], [$rec, $jefe, $caj]],
    [['vehicle-deliveries.store'], [$rec]],
    [['vehicle-deliveries.cancel'], []],
    [['mechanic-commissions.index'], [$jefe, $mec]],
    [['mechanic-commissions.view-all'], [$jefe]],
    [['mechanic-commissions.settle'], []],
    [['audit-logs.index', 'audit-logs.show', 'system-settings.update'], []],

    // 3. Fase 0, SEG-04
    [['operation-policies.index', 'operation-policies.update', 'operation-approvals.index', 'operation-approvals.show'], []],
    [[
        'invoices.approve-cancel', 'payments.approve-cancel', 'invoice-credit-notes.approve-cancel',
        'invoice-withholdings.approve-cancel', 'cash-sessions.approve-difference', 'payment-settlements.approve-difference',
        'payment-batches.approve-cancel', 'client-refunds.approve', 'client-credits.approve-cancel',
    ], []],

    // 3. Fase 1
    [['invoice-credit-notes.verify'], []],
    [['credit-note-documents.store', 'credit-note-documents.download'], [$caj]],
    [['credit-note-documents.destroy'], []],
    [['invoices.history'], [$caj]],
    [['reports.issuer-snapshots'], []],

    // 3. Fase 2A
    [['cash-registers.index', 'cash-registers.show'], [$caj]],
    [['cash-registers.store', 'cash-registers.update', 'cash-registers.destroy'], []],
    [['cash-sessions.index', 'cash-sessions.show', 'cash-sessions.open', 'cash-sessions.close'], [$caj]],
    [['cash-movements.store'], [$caj]],
    [['cash-movements.cancel'], []],
    [['clients.statement'], [$caj]],
    [['collection-actions.index', 'collection-actions.store', 'collection-actions.update'], [$caj]],

    // 3. Fase 2B
    [['client-credits.index', 'client-credits.show', 'client-credits.apply', 'client-credits.refund'], [$caj]],
    [['client-credits.cancel'], []],

    // 3. Fase 3
    [['bank-accounts.index', 'bank-accounts.show'], [$caj]],
    [['bank-accounts.store', 'bank-accounts.update', 'bank-accounts.destroy'], []],
    [['payment-settlements.index', 'payment-settlements.show', 'payment-settlements.confirm', 'payment-settlements.reject'], [$caj]],
    [['payment-settlements.cancel'], []],
    [['card-processors.index', 'card-processors.show'], [$caj]],
    [['card-processors.store', 'card-processors.update', 'card-processors.destroy'], []],
    [['payment-batches.index', 'payment-batches.show', 'payment-batches.store'], [$caj]],
    [['payment-batches.cancel'], []],
    [['bank-reconciliations.index', 'bank-reconciliations.store'], [$caj]],
    [['bank-reconciliations.cancel'], []],
    [['reports.settlements'], [$caj]],

    // 3. Fase 4
    [['claim-stages.index'], [$rec, $jefe, $caj]],
    [['claim-stages.store', 'claim-stages.update'], [$rec, $jefe]],
    [['insurer-requirements.index'], [$rec, $jefe, $caj]],
    [['insurer-requirements.store', 'insurer-requirements.update', 'insurer-requirements.destroy'], [$rec]],

    // 3. Fase 5
    [['insurers.statement', 'reports.insurers'], [$caj]],
];

$matrix = [];

foreach ($rows as [$permissions, $roles]) {
    foreach ($permissions as $permission) {
        $matrix[$permission] = $roles;
    }
}

return $matrix;
