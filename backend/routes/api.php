<?php

use App\Enums\SensitiveOperation;
use App\Http\Controllers\Api\AdvanceInvoiceController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankAccountController;
use App\Http\Controllers\Api\BankReconciliationController;
use App\Http\Controllers\Api\BankReconciliationDocumentController;
use App\Http\Controllers\Api\BankReconciliationItemController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\BudgetClientAcceptanceController;
use App\Http\Controllers\Api\BudgetController;
use App\Http\Controllers\Api\BudgetItemController;
use App\Http\Controllers\Api\CardProcessorController;
use App\Http\Controllers\Api\CardSettlementController;
use App\Http\Controllers\Api\CardSettlementDocumentController;
use App\Http\Controllers\Api\CashMovementController;
use App\Http\Controllers\Api\CashRegisterController;
use App\Http\Controllers\Api\CashSessionController;
use App\Http\Controllers\Api\CheckListController;
use App\Http\Controllers\Api\ClaimController;
use App\Http\Controllers\Api\ClaimDocumentController;
use App\Http\Controllers\Api\ClaimRequirementController;
use App\Http\Controllers\Api\ClaimStageController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\ClientCreditController;
use App\Http\Controllers\Api\ClientNotificationController;
use App\Http\Controllers\Api\ClientStatementController;
use App\Http\Controllers\Api\ClientVehicleController;
use App\Http\Controllers\Api\CollectionActionController;
use App\Http\Controllers\Api\CreditNoteDocumentController;
use App\Http\Controllers\Api\DiagnosticController;
use App\Http\Controllers\Api\DiagnosticItemController;
use App\Http\Controllers\Api\DiagnosticItemPhotoController;
use App\Http\Controllers\Api\DiagnosticItemTemplateController;
use App\Http\Controllers\Api\EstablishmentController;
use App\Http\Controllers\Api\InsurerAuthorizationController;
use App\Http\Controllers\Api\InsurerContactController;
use App\Http\Controllers\Api\InsurerController;
use App\Http\Controllers\Api\InsurerRequirementController;
use App\Http\Controllers\Api\InsurerStatementController;
use App\Http\Controllers\Api\InternalExceptionController;
use App\Http\Controllers\Api\InventoryMovementController;
use App\Http\Controllers\Api\InventoryOperationController;
use App\Http\Controllers\Api\InventoryStockController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\InvoiceCreditNoteController;
use App\Http\Controllers\Api\InvoiceHistoryController;
use App\Http\Controllers\Api\InvoiceStampController;
use App\Http\Controllers\Api\InvoiceWithholdingController;
use App\Http\Controllers\Api\MaintenancePlanController;
use App\Http\Controllers\Api\MechanicCommissionController;
use App\Http\Controllers\Api\MechanicController;
use App\Http\Controllers\Api\OperationApprovalController;
use App\Http\Controllers\Api\OperationPolicyController;
use App\Http\Controllers\Api\PartCategoryController;
use App\Http\Controllers\Api\PartController;
use App\Http\Controllers\Api\PartSupplierController;
use App\Http\Controllers\Api\PaymentBatchController;
use App\Http\Controllers\Api\PaymentBatchSettlementController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentSettlementController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\ReceptionCheckListController;
use App\Http\Controllers\Api\ReceptionController;
use App\Http\Controllers\Api\ReceptionPhotoController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\ServiceCategoryController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\SupplierPaymentController;
use App\Http\Controllers\Api\SystemSettingController;
use App\Http\Controllers\Api\UserNotificationController;
use App\Http\Controllers\Api\UserPreferenceController;
use App\Http\Controllers\Api\UserRoleController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\VehicleDeliveryController;
use App\Http\Controllers\Api\VehicleHistoryController;
use App\Http\Controllers\Api\VehicleMaintenanceController;
use App\Http\Controllers\Api\VehicleModelController;
use App\Http\Controllers\Api\WorkOrderAllocationController;
use App\Http\Controllers\Api\WorkOrderController;
use App\Http\Controllers\Api\WorkOrderItemController;
use App\Http\Controllers\Api\WorkOrderItemMechanicController;
use App\Http\Controllers\Api\WorkOrderPartController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);

// Logo del sistema (público: el login lo muestra antes de autenticar).
Route::get('/branding', [SystemSettingController::class, 'branding'])->name('branding.show');

Route::middleware('auth:sanctum')->scopeBindings()->group(function () {

    Route::post('/logout', [AuthController::class, 'logout']);

    // Usuario autenticado con los nombres de sus permisos (sin permiso específico).
    Route::get('/me', [AuthController::class, 'me']);

    Route::apiResource('users', UserRoleController::class);

    Route::apiResource('permissions', PermissionController::class);

    // Antes del apiResource: si no, roles/{role} captura la URL.
    Route::get('/roles/permissions-grouped-by-module', [RoleController::class, 'permissionsGroupedByModule'])->name('roles.permissions-grouped-by-module');

    Route::apiResource('roles', RoleController::class);

    Route::apiResource('mechanics', MechanicController::class);

    Route::apiResource('clients', ClientController::class);

    Route::apiResource('clients.vehicles', ClientVehicleController::class)->only(['index', 'store', 'show']);

    // COB-05: estado de cuenta del cliente (JSON, CSV o PDF).
    Route::get('clients/{client}/statement', [ClientStatementController::class, 'show'])->name('clients.statement');

    // COB-06: gestiones de cobranza (sin baja). Antes del apiResource: si no, collection-actions/{id} captura la URL.
    Route::get('collection-actions/assignees', [CollectionActionController::class, 'assignees'])->name('collection-actions.assignees');
    Route::apiResource('collection-actions', CollectionActionController::class)->only(['index', 'store', 'show', 'update']);

    Route::apiResource('brands', BrandController::class);

    Route::apiResource('vehicle-models', VehicleModelController::class);

    Route::apiResource('vehicles', VehicleController::class);

    Route::apiResource('checklists', CheckListController::class);

    Route::apiResource('receptions', ReceptionController::class);

    Route::post('receptions/{reception}/cancel', [ReceptionController::class, 'cancel'])->name('receptions.cancel');

    // Siniestros (M3).
    Route::apiResource('claims', ClaimController::class)->except(['update', 'destroy']);

    Route::patch('claims/{claim}', [ClaimController::class, 'update'])->name('claims.update');

    Route::post('claims/{claim}/cancel', [ClaimController::class, 'cancel'])->name('claims.cancel');

    Route::get('receptions/{reception}/claim', [ClaimController::class, 'forReception'])->name('receptions.claim');

    Route::get('claims/{claim}/summary', [ClaimController::class, 'summary'])->name('claims.summary');

    // Línea de tiempo (SIN-04): cada categoría con su permiso.
    Route::get('claims/{claim}/timeline', [ClaimController::class, 'timeline'])->name('claims.timeline');

    // Etapas del siniestro y tablero (SIN-02).
    Route::get('claim-stages/board', [ClaimStageController::class, 'board'])->name('claim-stages.board');

    Route::get('claim-stages/assignees', [ClaimStageController::class, 'assignees'])->name('claim-stages.assignees');

    Route::get('claims/{claim}/stages', [ClaimStageController::class, 'index'])->name('claims.stages.index');

    Route::post('claims/{claim}/stages', [ClaimStageController::class, 'store'])->name('claims.stages.store');

    Route::patch('claims/{claim}/stages/{stage}', [ClaimStageController::class, 'update'])->name('claims.stages.update');

    Route::post('claims/{claim}/stages/{stage}/close', [ClaimStageController::class, 'close'])->name('claims.stages.close');

    // Lista de control de los requisitos de la aseguradora (SIN-03): solo informativa. El requisito no es una relación
    // del siniestro: ClaimRequirementController comprueba que sea de su aseguradora.
    Route::get('claims/{claim}/requirements', [ClaimRequirementController::class, 'index'])->name('claims.requirements.index');

    Route::put('claims/{claim}/requirements/{requirement}', [ClaimRequirementController::class, 'update'])
        ->withoutScopedBindings()->name('claims.requirements.update');

    // Documentos privados del siniestro (M4): solo se descargan por la API.
    Route::apiResource('claims.documents', ClaimDocumentController::class)->only(['index', 'store', 'destroy']);

    Route::get('claims/{claim}/documents/{document}/download', [ClaimDocumentController::class, 'download'])->name('claims.documents.download');

    Route::get('/reception-check-lists/{receptionCheckList}', [ReceptionCheckListController::class, 'show'])->name('reception-check-lists.show');

    Route::patch('/reception-check-lists/{receptionCheckList}', [ReceptionCheckListController::class, 'update'])->name('reception-check-lists.update');

    Route::apiResource('receptions.photos', ReceptionPhotoController::class)->except(['show']);

    Route::get('receptions/{reception}/photos/{photo}/file', [ReceptionPhotoController::class, 'file'])->name('receptions.photos.file');

    Route::apiResource('diagnostics', DiagnosticController::class);

    Route::apiResource('diagnostic-items', DiagnosticItemController::class);

    Route::apiResource('diagnostic-items.photos', DiagnosticItemPhotoController::class)->except(['show']);

    Route::get('diagnostic-items/{diagnostic_item}/photos/{photo}/file', [DiagnosticItemPhotoController::class, 'file'])->name('diagnostic-items.photos.file');

    Route::apiResource('diagnostic-item-templates', DiagnosticItemTemplateController::class)->except(['update']);

    Route::patch('diagnostic-item-templates/{diagnostic_item_template}', [DiagnosticItemTemplateController::class, 'update'])->name('diagnostic-item-templates.update');

    Route::post('diagnostic-item-templates/{diagnostic_item_template}/activate', [DiagnosticItemTemplateController::class, 'activate'])->name('diagnostic-item-templates.activate');

    Route::post('diagnostic-item-templates/{diagnostic_item_template}/deactivate', [DiagnosticItemTemplateController::class, 'deactivate'])->name('diagnostic-item-templates.deactivate');

    // Aseguradoras (M2) y sus contactos.
    Route::apiResource('insurers', InsurerController::class)->except(['update']);

    Route::patch('insurers/{insurer}', [InsurerController::class, 'update'])->name('insurers.update');

    Route::post('insurers/{insurer}/activate', [InsurerController::class, 'activate'])->name('insurers.activate');

    Route::post('insurers/{insurer}/deactivate', [InsurerController::class, 'deactivate'])->name('insurers.deactivate');

    // Estado de cuenta por aseguradora (ASE-01): JSON, CSV o PDF.
    Route::get('insurers/{insurer}/statement', [InsurerStatementController::class, 'show'])->name('insurers.statement');

    Route::apiResource('insurers.contacts', InsurerContactController::class)->except(['show', 'update']);

    Route::patch('insurers/{insurer}/contacts/{contact}', [InsurerContactController::class, 'update'])->name('insurers.contacts.update');

    // Requisitos de la aseguradora (SIN-03): lista de control informativa de sus siniestros.
    Route::apiResource('insurers.requirements', InsurerRequirementController::class)->except(['show', 'update']);

    Route::patch('insurers/{insurer}/requirements/{requirement}', [InsurerRequirementController::class, 'update'])->name('insurers.requirements.update');

    Route::apiResource('budgets', BudgetController::class);

    Route::post('budgets/{budget}/send', [BudgetController::class, 'send'])->name('budgets.send');

    Route::post('budgets/{budget}/approve', [BudgetController::class, 'approve'])->name('budgets.approve');

    Route::post('budgets/{budget}/reject', [BudgetController::class, 'reject'])->name('budgets.reject');

    Route::post('budgets/{budget}/cancel', [BudgetController::class, 'cancel'])->name('budgets.cancel');

    Route::post('budgets/{budget}/reopen', [BudgetController::class, 'reopen'])->name('budgets.reopen');

    Route::get('budgets/{budget}/pdf', [BudgetController::class, 'pdf'])->name('budgets.pdf');

    // Envío del presupuesto a la aseguradora (SIN-01).
    Route::put('budgets/{budget}/insurer-sent', [BudgetController::class, 'insurerSent'])->name('budgets.insurer-sent');

    Route::apiResource('budgets.items', BudgetItemController::class);

    // Autorizaciones de la aseguradora (M6): versionadas e inmutables.
    Route::apiResource('budgets.insurer-authorizations', InsurerAuthorizationController::class)->only(['index', 'store', 'show']);

    // Respuestas del cliente y re-aceptación del dueño (M7).
    Route::apiResource('budgets.client-acceptances', BudgetClientAcceptanceController::class)->only(['index', 'store']);

    // Excepciones internas del flujo de siniestros (M7): inmutables.
    Route::apiResource('internal-exceptions', InternalExceptionController::class)->only(['index', 'store', 'show']);

    Route::apiResource('work-orders', WorkOrderController::class)->except(['update', 'destroy']);

    Route::patch('work-orders/{work_order}', [WorkOrderController::class, 'update'])->name('work-orders.update');

    Route::post('work-orders/{workOrder}/start', [WorkOrderController::class, 'start'])->name('work-orders.start');

    Route::post('work-orders/{workOrder}/pause', [WorkOrderController::class, 'pause'])->name('work-orders.pause');

    Route::post('work-orders/{workOrder}/resume', [WorkOrderController::class, 'resume'])->name('work-orders.resume');

    Route::post('work-orders/{workOrder}/complete', [WorkOrderController::class, 'complete'])->name('work-orders.complete');

    Route::post('work-orders/{workOrder}/cancel', [WorkOrderController::class, 'cancel'])->name('work-orders.cancel');

    Route::post('work-orders/{workOrder}/items/{item}/start', [WorkOrderItemController::class, 'start'])->name('work-orders.items.start');

    Route::post('work-orders/{workOrder}/items/{item}/complete', [WorkOrderItemController::class, 'complete'])->name('work-orders.items.complete');

    Route::post('work-orders/{workOrder}/items/{item}/cancel', [WorkOrderItemController::class, 'cancel'])->name('work-orders.items.cancel');

    Route::get('work-orders/{workOrder}/items/{item}/mechanics', [WorkOrderItemMechanicController::class, 'index'])->name('work-orders.items.mechanics.index');

    Route::put('work-orders/{workOrder}/items/{item}/mechanics', [WorkOrderItemMechanicController::class, 'sync'])->name('work-orders.items.mechanics.sync');

    Route::patch('work-orders/{workOrder}/items/{item}/mechanics/{mechanic}/hours', [WorkOrderItemMechanicController::class, 'logHours'])->name('work-orders.items.mechanics.hours');

    Route::get('mechanics/{mechanic}/commissions', [MechanicCommissionController::class, 'index'])->name('mechanics.commissions.index');

    Route::post('mechanics/{mechanic}/commissions/settle', [MechanicCommissionController::class, 'settle'])->name('mechanics.commissions.settle');

    Route::get('invoice-stamps', [InvoiceStampController::class, 'index'])->name('invoice-stamps.index');

    Route::post('invoice-stamps', [InvoiceStampController::class, 'store'])->name('invoice-stamps.store');

    Route::patch('invoice-stamps/{invoiceStamp}', [InvoiceStampController::class, 'update'])->name('invoice-stamps.update');

    // FAC-08: establecimientos con dirección propia, con los permisos de los timbrados.
    Route::get('establishments', [EstablishmentController::class, 'index'])->name('establishments.index');

    Route::post('establishments', [EstablishmentController::class, 'store'])->name('establishments.store');

    Route::patch('establishments/{establishment}', [EstablishmentController::class, 'update'])->name('establishments.update');

    Route::post('work-orders/{workOrder}/invoice', [InvoiceController::class, 'storeFromWorkOrder'])->name('work-orders.invoice.store');

    // COB-08: facturas de anticipo de la OT; después siguen el circuito de cualquier factura.
    Route::post('work-orders/{workOrder}/advance-invoices', [AdvanceInvoiceController::class, 'store'])->name('work-orders.advance-invoices.store');

    Route::get('advance-invoices', [AdvanceInvoiceController::class, 'index'])->name('advance-invoices.index');

    Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');

    Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');

    Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->name('invoices.pdf');

    // FAC-06: historial de la factura y de lo que cuelga de ella, desde la auditoría.
    Route::get('invoices/{invoice}/history', [InvoiceHistoryController::class, 'index'])->name('invoices.history');

    Route::patch('invoices/{invoice}', [InvoiceController::class, 'update'])->name('invoices.update');

    Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy'])->name('invoices.destroy');

    Route::patch('invoices/{invoice}/items/{item}', [InvoiceController::class, 'updateItem'])->name('invoices.items.update');

    Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue'])->name('invoices.issue');

    Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->name('invoices.cancel');

    // Notas de crédito emitidas fuera del sistema (P10): se registran y se anulan, no se editan.
    Route::get('invoices/{invoice}/credit-notes', [InvoiceCreditNoteController::class, 'index'])->name('invoices.credit-notes.index');

    Route::post('invoices/{invoice}/credit-notes', [InvoiceCreditNoteController::class, 'store'])->name('invoices.credit-notes.store');

    Route::get('invoices/{invoice}/credit-notes/{creditNote}', [InvoiceCreditNoteController::class, 'show'])->name('invoices.credit-notes.show');

    Route::post('invoices/{invoice}/credit-notes/{creditNote}/cancel', [InvoiceCreditNoteController::class, 'cancel'])->name('invoices.credit-notes.cancel');

    // FAC-03: verificación de la nota y sus adjuntos (PDF, XML o foto del documento emitido).
    Route::post('invoices/{invoice}/credit-notes/{creditNote}/verify', [InvoiceCreditNoteController::class, 'verify'])->name('invoices.credit-notes.verify');

    Route::post('invoices/{invoice}/credit-notes/{creditNote}/documents', [CreditNoteDocumentController::class, 'store'])->name('invoices.credit-notes.documents.store');

    Route::get('invoices/{invoice}/credit-notes/{creditNote}/documents/{document}/download', [CreditNoteDocumentController::class, 'download'])->name('invoices.credit-notes.documents.download');

    Route::delete('invoices/{invoice}/credit-notes/{creditNote}/documents/{document}', [CreditNoteDocumentController::class, 'destroy'])->name('invoices.credit-notes.documents.destroy');

    // Retenciones de IVA o renta sobre facturas a crédito (M12): se registran y se anulan, no se editan.
    Route::get('invoices/{invoice}/withholdings', [InvoiceWithholdingController::class, 'index'])->name('invoices.withholdings.index');

    Route::post('invoices/{invoice}/withholdings', [InvoiceWithholdingController::class, 'store'])->name('invoices.withholdings.store');

    Route::get('invoices/{invoice}/withholdings/{withholding}', [InvoiceWithholdingController::class, 'show'])->name('invoices.withholdings.show');

    Route::post('invoices/{invoice}/withholdings/{withholding}/cancel', [InvoiceWithholdingController::class, 'cancel'])->name('invoices.withholdings.cancel');

    Route::post('invoices/{invoice}/payments', [PaymentController::class, 'store'])->name('invoices.payments.store');

    // COB-01: cajas o puestos de cobro y sus usuarios autorizados.
    Route::get('cash-registers', [CashRegisterController::class, 'index'])->name('cash-registers.index');

    Route::post('cash-registers', [CashRegisterController::class, 'store'])->name('cash-registers.store');

    Route::get('cash-registers/{cashRegister}', [CashRegisterController::class, 'show'])->name('cash-registers.show');

    Route::patch('cash-registers/{cashRegister}', [CashRegisterController::class, 'update'])->name('cash-registers.update');

    Route::delete('cash-registers/{cashRegister}', [CashRegisterController::class, 'destroy'])->name('cash-registers.destroy');

    // CON-01: cuentas bancarias del taller.
    Route::get('bank-accounts', [BankAccountController::class, 'index'])->name('bank-accounts.index');

    Route::post('bank-accounts', [BankAccountController::class, 'store'])->name('bank-accounts.store');

    Route::get('bank-accounts/{bankAccount}', [BankAccountController::class, 'show'])->name('bank-accounts.show');

    Route::patch('bank-accounts/{bankAccount}', [BankAccountController::class, 'update'])->name('bank-accounts.update');

    Route::delete('bank-accounts/{bankAccount}', [BankAccountController::class, 'destroy'])->name('bank-accounts.destroy');

    // CON-02b: procesadoras de tarjeta.
    Route::get('card-processors', [CardProcessorController::class, 'index'])->name('card-processors.index');

    Route::post('card-processors', [CardProcessorController::class, 'store'])->name('card-processors.store');

    Route::get('card-processors/{cardProcessor}', [CardProcessorController::class, 'show'])->name('card-processors.show');

    Route::patch('card-processors/{cardProcessor}', [CardProcessorController::class, 'update'])->name('card-processors.update');

    Route::delete('card-processors/{cardProcessor}', [CardProcessorController::class, 'destroy'])->name('card-processors.destroy');

    // COB-02 a COB-04: sesiones de caja, movimientos manuales y cierre con arqueo.
    Route::get('cash-sessions', [CashSessionController::class, 'index'])->name('cash-sessions.index');

    // Antes de cash-sessions/{cashSession}: si no, la ruta con parámetro captura "current".
    Route::get('cash-sessions/current', [CashSessionController::class, 'current'])->name('cash-sessions.current');

    Route::post('cash-sessions', [CashSessionController::class, 'store'])->name('cash-sessions.store');

    Route::get('cash-sessions/{cashSession}', [CashSessionController::class, 'show'])->name('cash-sessions.show');

    Route::post('cash-sessions/{cashSession}/close', [CashSessionController::class, 'close'])->name('cash-sessions.close');

    Route::get('cash-sessions/{cashSession}/movements', [CashMovementController::class, 'index'])->name('cash-sessions.movements.index');

    Route::post('cash-sessions/{cashSession}/movements', [CashMovementController::class, 'store'])->name('cash-sessions.movements.store');

    Route::post('cash-movements/{cashMovement}/cancel', [CashMovementController::class, 'cancel'])->name('cash-movements.cancel');

    // Antes de payments/{payment}: si no, la ruta con parámetro captura "summary".
    Route::get('payments/summary', [PaymentController::class, 'summary'])->name('payments.summary');

    Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');

    Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');

    Route::get('payments/{payment}/receipt', [PaymentController::class, 'receipt'])->name('payments.receipt');

    Route::post('payments/{payment}/cancel', [PaymentController::class, 'cancel'])->name('payments.cancel');

    // CON-02a: acreditación de los cobros por transferencia y cheque.
    Route::post('payments/{payment}/settlement', [PaymentSettlementController::class, 'confirm'])->name('payment-settlements.confirm');

    Route::post('payments/{payment}/settlement/reject', [PaymentSettlementController::class, 'reject'])->name('payment-settlements.reject');

    // Antes de payment-settlements/{paymentSettlement}: si no, la ruta con parámetro captura "pending".
    Route::get('payment-settlements/pending', [PaymentSettlementController::class, 'pending'])->name('payment-settlements.pending');

    Route::get('payment-settlements', [PaymentSettlementController::class, 'index'])->name('payment-settlements.index');

    Route::get('payment-settlements/{paymentSettlement}', [PaymentSettlementController::class, 'show'])->name('payment-settlements.show');

    Route::post('payment-settlements/{paymentSettlement}/cancel', [PaymentSettlementController::class, 'cancel'])->name('payment-settlements.cancel');

    // CON-02b: liquidaciones de tarjeta de las procesadoras y sus adjuntos.
    Route::get('card-settlements', [CardSettlementController::class, 'index'])->name('card-settlements.index');

    // Antes de card-settlements/{cardSettlement}: no es una liquidación.
    Route::post('card-settlements/preview', [CardSettlementController::class, 'preview'])->name('card-settlements.preview');

    Route::post('card-settlements', [CardSettlementController::class, 'store'])->name('card-settlements.store');

    Route::get('card-settlements/{cardSettlement}', [CardSettlementController::class, 'show'])->name('card-settlements.show');

    Route::post('card-settlements/{cardSettlement}/cancel', [CardSettlementController::class, 'cancel'])->name('card-settlements.cancel');

    // CON-03: lotes de pago (docs/diseno-con-03.md).
    Route::get('payment-batches', [PaymentBatchController::class, 'index'])->name('payment-batches.index');

    // Antes de payment-batches/{paymentBatch}: no es un lote.
    Route::post('payment-batches/preview', [PaymentBatchController::class, 'preview'])->name('payment-batches.preview');

    Route::post('payment-batches', [PaymentBatchController::class, 'store'])->name('payment-batches.store');

    Route::get('payment-batches/{paymentBatch}', [PaymentBatchController::class, 'show'])->name('payment-batches.show');

    Route::post('payment-batches/{paymentBatch}/cancel', [PaymentBatchController::class, 'cancel'])->name('payment-batches.cancel');

    Route::post('payment-batches/{paymentBatch}/settlement', [PaymentBatchSettlementController::class, 'confirm'])->name('payment-batch-settlements.confirm');

    Route::post('payment-batches/{paymentBatch}/settlement/reject', [PaymentBatchSettlementController::class, 'reject'])->name('payment-batch-settlements.reject');

    Route::post('payment-batch-settlements/{paymentBatchSettlement}/cancel', [PaymentBatchSettlementController::class, 'cancel'])->name('payment-batch-settlements.cancel');

    // COB-07 y COB-09: saldos a favor, aplicaciones y devoluciones (docs/diseno-cob-saldos.md).
    Route::get('client-credits', [ClientCreditController::class, 'index'])->name('client-credits.index');

    Route::get('client-credits/{clientCredit}', [ClientCreditController::class, 'show'])->name('client-credits.show');

    Route::post('client-credits/{clientCredit}/applications', [ClientCreditController::class, 'apply'])->name('client-credits.apply');

    Route::post('client-credits/{clientCredit}/refunds', [ClientCreditController::class, 'refund'])->name('client-credits.refund');

    Route::post('client-credits/{clientCredit}/write-off', [ClientCreditController::class, 'writeOff'])->name('client-credits.write-off');

    Route::post('client-credit-applications/{clientCreditApplication}/cancel', [ClientCreditController::class, 'cancelApplication'])->name('client-credit-applications.cancel');

    Route::get('client-refunds/{clientRefund}/pdf', [ClientCreditController::class, 'refundPdf'])->name('client-refunds.pdf');

    Route::post('client-refunds/{clientRefund}/cancel', [ClientCreditController::class, 'cancelRefund'])->name('client-refunds.cancel');

    Route::post('card-settlements/{cardSettlement}/documents', [CardSettlementDocumentController::class, 'store'])->name('card-settlements.documents.store');

    Route::get('card-settlements/{cardSettlement}/documents/{document}/download', [CardSettlementDocumentController::class, 'download'])->name('card-settlements.documents.download');

    Route::delete('card-settlements/{cardSettlement}/documents/{document}', [CardSettlementDocumentController::class, 'destroy'])->name('card-settlements.documents.destroy');

    // CON-04: conciliación contra el extracto (docs/diseno-con-04.md).
    Route::get('bank-reconciliations', [BankReconciliationController::class, 'index'])->name('bank-reconciliations.index');

    Route::post('bank-reconciliations', [BankReconciliationController::class, 'store'])->name('bank-reconciliations.store');

    Route::get('bank-reconciliations/{bankReconciliation}', [BankReconciliationController::class, 'show'])->name('bank-reconciliations.show');

    Route::patch('bank-reconciliations/{bankReconciliation}', [BankReconciliationController::class, 'update'])->name('bank-reconciliations.update');

    Route::get('bank-reconciliations/{bankReconciliation}/movements', [BankReconciliationController::class, 'movements'])->name('bank-reconciliations.movements');

    Route::post('bank-reconciliations/{bankReconciliation}/close', [BankReconciliationController::class, 'close'])->name('bank-reconciliations.close');

    Route::post('bank-reconciliations/{bankReconciliation}/cancel', [BankReconciliationController::class, 'cancel'])->name('bank-reconciliations.cancel');

    Route::post('bank-reconciliations/{bankReconciliation}/items', [BankReconciliationItemController::class, 'store'])->name('bank-reconciliations.items.store');

    Route::delete('bank-reconciliations/{bankReconciliation}/items/{item}', [BankReconciliationItemController::class, 'destroy'])->name('bank-reconciliations.items.destroy');

    Route::post('bank-reconciliations/{bankReconciliation}/unregistered-lines', [BankReconciliationItemController::class, 'storeUnregisteredLine'])->name('bank-reconciliations.unregistered-lines.store');

    Route::delete('bank-reconciliations/{bankReconciliation}/unregistered-lines/{unregisteredLine}', [BankReconciliationItemController::class, 'destroyUnregisteredLine'])->name('bank-reconciliations.unregistered-lines.destroy');

    Route::post('bank-reconciliations/{bankReconciliation}/documents', [BankReconciliationDocumentController::class, 'store'])->name('bank-reconciliations.documents.store');

    Route::get('bank-reconciliations/{bankReconciliation}/documents/{document}', [BankReconciliationDocumentController::class, 'download'])->name('bank-reconciliations.documents.download');

    // SEG-04: autorización adicional de operaciones sensibles.
    Route::get('operation-policies', [OperationPolicyController::class, 'index'])->name('operation-policies.index');
    Route::patch('operation-policies/{operation}', [OperationPolicyController::class, 'update'])
        ->whereIn('operation', SensitiveOperation::values())
        ->name('operation-policies.update');

    Route::get('operation-approvals', [OperationApprovalController::class, 'index'])->name('operation-approvals.index');
    Route::get('operation-approvals/{operationApproval}', [OperationApprovalController::class, 'show'])->name('operation-approvals.show');
    Route::post('operation-approvals/{operationApproval}/approve', [OperationApprovalController::class, 'approve'])->name('operation-approvals.approve');
    Route::post('operation-approvals/{operationApproval}/reject', [OperationApprovalController::class, 'reject'])->name('operation-approvals.reject');
    Route::post('operation-approvals/{operationApproval}/withdraw', [OperationApprovalController::class, 'withdraw'])->name('operation-approvals.withdraw');

    Route::post('receptions/{reception}/delivery', [VehicleDeliveryController::class, 'store'])->name('receptions.delivery.store');

    Route::get('vehicle-deliveries', [VehicleDeliveryController::class, 'index'])->name('vehicle-deliveries.index');

    Route::get('vehicle-deliveries/{delivery}', [VehicleDeliveryController::class, 'show'])->name('vehicle-deliveries.show');

    Route::get('vehicle-deliveries/{delivery}/pdf', [VehicleDeliveryController::class, 'pdf'])->name('vehicle-deliveries.pdf');

    Route::get('vehicle-deliveries/{delivery}/signature', [VehicleDeliveryController::class, 'signature'])->name('vehicle-deliveries.signature');

    Route::post('vehicle-deliveries/{delivery}/cancel', [VehicleDeliveryController::class, 'cancel'])->name('vehicle-deliveries.cancel');

    Route::get('vehicles/{vehicle}/history', [VehicleHistoryController::class, 'show'])->name('vehicles.history.show');

    Route::get('vehicles/{vehicle}/history/parts', [VehicleHistoryController::class, 'parts'])->name('vehicles.history.parts');

    Route::get('vehicles/{vehicle}/history/mileage', [VehicleHistoryController::class, 'mileage'])->name('vehicles.history.mileage');

    Route::apiResource('maintenance-plans', MaintenancePlanController::class)->except(['update']);

    Route::patch('maintenance-plans/{maintenancePlan}', [MaintenancePlanController::class, 'update'])->name('maintenance-plans.update');

    Route::get('vehicles/{vehicle}/maintenances', [VehicleMaintenanceController::class, 'index'])->name('vehicles.maintenances.index');

    Route::post('vehicles/{vehicle}/maintenances', [VehicleMaintenanceController::class, 'record'])->name('vehicles.maintenances.record');

    // El plan no es una relación del vehículo: sin scoped binding.
    Route::patch('vehicles/{vehicle}/maintenances/{maintenancePlan}', [VehicleMaintenanceController::class, 'configure'])
        ->withoutScopedBindings()
        ->name('vehicles.maintenances.configure');

    Route::get('maintenance/alerts', [VehicleMaintenanceController::class, 'alerts'])->name('maintenance.alerts');

    Route::get('dashboard', [ReportController::class, 'dashboard'])->name('dashboard');

    Route::get('reports/sales', [ReportController::class, 'sales'])->name('reports.sales');

    Route::get('reports/budgets', [ReportController::class, 'budgets'])->name('reports.budgets');

    Route::get('reports/profitability', [ReportController::class, 'profitability'])->name('reports.profitability');

    Route::get('reports/productivity', [ReportController::class, 'productivity'])->name('reports.productivity');

    Route::get('reports/inventory', [ReportController::class, 'inventory'])->name('reports.inventory');

    Route::get('reports/clients', [ReportController::class, 'clients'])->name('reports.clients');

    // Reportes del módulo de aseguradoras (M11).
    Route::get('reports/receivables', [ReportController::class, 'receivables'])->name('reports.receivables');

    Route::get('reports/claims', [ReportController::class, 'claims'])->name('reports.claims');

    // Reporte de aseguradoras (ASE-03).
    Route::get('reports/insurers', [ReportController::class, 'insurers'])->name('reports.insurers');

    // Documentos sin copia de los datos del emisor (FAC-01).
    Route::get('reports/issuer-snapshots', [ReportController::class, 'issuerSnapshots'])->name('reports.issuer-snapshots');

    // Pendientes, comisiones y diferencias de la acreditación de los cobros (CON-05).
    Route::get('reports/settlements/pending', [ReportController::class, 'settlementsPending'])->name('reports.settlements.pending');

    Route::get('reports/settlements/fees', [ReportController::class, 'settlementsFees'])->name('reports.settlements.fees');

    Route::get('reports/settlements/differences', [ReportController::class, 'settlementsDifferences'])->name('reports.settlements.differences');

    Route::get('service-categories', [ServiceCategoryController::class, 'index'])->name('service-categories.index');

    Route::apiResource('services', ServiceController::class)->except(['update']);

    Route::patch('services/{service}', [ServiceController::class, 'update'])->name('services.update');

    Route::post('services/{service}/activate', [ServiceController::class, 'activate'])->name('services.activate');

    Route::post('services/{service}/deactivate', [ServiceController::class, 'deactivate'])->name('services.deactivate');

    Route::get('work-orders/{workOrder}/parts', [WorkOrderPartController::class, 'index'])->name('work-orders.parts.index');

    Route::post('work-orders/{workOrder}/parts', [WorkOrderPartController::class, 'store'])->name('work-orders.parts.store');

    Route::patch('work-orders/{workOrder}/parts/{part}', [WorkOrderPartController::class, 'update'])->name('work-orders.parts.update');

    Route::post('work-orders/{workOrder}/parts/{part}/approve', [WorkOrderPartController::class, 'approve'])->name('work-orders.parts.approve');

    Route::post('work-orders/{workOrder}/parts/{part}/reject', [WorkOrderPartController::class, 'reject'])->name('work-orders.parts.reject');

    // Reparto económico de la OT de un siniestro (M8): borrador editable, confirmación con R1–R7 y versiones.
    Route::get('work-orders/{workOrder}/allocations', [WorkOrderAllocationController::class, 'index'])->name('work-orders.allocations.index');

    Route::post('work-orders/{workOrder}/allocations', [WorkOrderAllocationController::class, 'store'])->name('work-orders.allocations.store');

    Route::get('work-orders/{workOrder}/allocations/{allocation}', [WorkOrderAllocationController::class, 'show'])->name('work-orders.allocations.show');

    Route::patch('work-orders/{workOrder}/allocations/{allocation}', [WorkOrderAllocationController::class, 'update'])->name('work-orders.allocations.update');

    Route::delete('work-orders/{workOrder}/allocations/{allocation}', [WorkOrderAllocationController::class, 'destroy'])->name('work-orders.allocations.destroy');

    Route::post('work-orders/{workOrder}/allocations/{allocation}/confirm', [WorkOrderAllocationController::class, 'confirm'])->name('work-orders.allocations.confirm');

    // Factura de un responsable desde el reparto confirmado (M9).
    Route::post('work-orders/{workOrder}/allocations/{allocation}/invoices', [WorkOrderAllocationController::class, 'invoice'])->name('work-orders.allocations.invoices.store');

    Route::post('work-orders/{workOrder}/parts/{part}/reserve', [WorkOrderPartController::class, 'reserve'])->name('work-orders.parts.reserve');

    Route::post('work-orders/{workOrder}/parts/{part}/consume', [WorkOrderPartController::class, 'consume'])->name('work-orders.parts.consume');

    Route::post('work-orders/{workOrder}/parts/{part}/return', [WorkOrderPartController::class, 'returnToStock'])->name('work-orders.parts.return');

    Route::post('work-orders/{workOrder}/parts/{part}/cancel', [WorkOrderPartController::class, 'cancel'])->name('work-orders.parts.cancel');

    Route::apiResource('part-categories', PartCategoryController::class)->except(['update']);

    Route::patch('part-categories/{part_category}', [PartCategoryController::class, 'update'])->name('part-categories.update');

    Route::apiResource('suppliers', SupplierController::class)->except(['update']);

    Route::patch('suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');

    Route::apiResource('parts', PartController::class)->except(['update']);

    Route::patch('parts/{part}', [PartController::class, 'update'])->name('parts.update');

    Route::post('parts/{part}/activate', [PartController::class, 'activate'])->name('parts.activate');

    Route::post('parts/{part}/deactivate', [PartController::class, 'deactivate'])->name('parts.deactivate');

    Route::post('parts/{part}/discontinue', [PartController::class, 'discontinue'])->name('parts.discontinue');

    Route::post('parts/{part}/suppliers', [PartSupplierController::class, 'store'])->name('parts.suppliers.store');

    Route::patch('parts/{part}/suppliers/{supplier}', [PartSupplierController::class, 'update'])->name('parts.suppliers.update');

    Route::delete('parts/{part}/suppliers/{supplier}', [PartSupplierController::class, 'destroy'])->name('parts.suppliers.destroy');

    Route::get('parts/{part}/movements', [InventoryMovementController::class, 'partMovements'])->name('parts.movements.index');

    Route::get('inventory/stocks', [InventoryStockController::class, 'index'])->name('inventory.stocks.index');

    Route::get('inventory/movements', [InventoryMovementController::class, 'index'])->name('inventory.movements.index');

    Route::get('inventory/movements/{movement}', [InventoryMovementController::class, 'show'])->name('inventory.movements.show');

    Route::post('inventory/entries', [InventoryOperationController::class, 'storeEntry'])->name('inventory.entries.store');

    Route::post('inventory/exits', [InventoryOperationController::class, 'storeExit'])->name('inventory.exits.store');

    Route::post('inventory/adjustments', [InventoryOperationController::class, 'storeAdjustment'])->name('inventory.adjustments.store');

    Route::get('purchases', [PurchaseController::class, 'index'])->name('purchases.index');

    Route::post('purchases', [PurchaseController::class, 'store'])->name('purchases.store');

    Route::get('purchases/{purchase}', [PurchaseController::class, 'show'])->name('purchases.show');

    Route::patch('purchases/{purchase}', [PurchaseController::class, 'update'])->name('purchases.update');

    Route::delete('purchases/{purchase}', [PurchaseController::class, 'destroy'])->name('purchases.destroy');

    Route::post('purchases/{purchase}/items', [PurchaseController::class, 'storeItem'])->name('purchases.items.store');

    Route::patch('purchases/{purchase}/items/{item}', [PurchaseController::class, 'updateItem'])->name('purchases.items.update');

    Route::delete('purchases/{purchase}/items/{item}', [PurchaseController::class, 'destroyItem'])->name('purchases.items.destroy');

    Route::post('purchases/{purchase}/receive', [PurchaseController::class, 'receive'])->name('purchases.receive');

    Route::post('purchases/{purchase}/cancel', [PurchaseController::class, 'cancel'])->name('purchases.cancel');

    Route::get('purchases/{purchase}/payments', [SupplierPaymentController::class, 'purchasePayments'])->name('purchases.payments.index');

    Route::post('purchases/{purchase}/payments', [SupplierPaymentController::class, 'store'])->name('purchases.payments.store');

    // Antes de supplier-payments/{supplierPayment}: si no, la ruta con parámetro captura "summary".
    Route::get('supplier-payments/summary', [SupplierPaymentController::class, 'summary'])->name('supplier-payments.summary');

    Route::get('supplier-payments', [SupplierPaymentController::class, 'index'])->name('supplier-payments.index');

    Route::get('supplier-payments/{supplierPayment}', [SupplierPaymentController::class, 'show'])->name('supplier-payments.show');

    Route::post('supplier-payments/{supplierPayment}/cancel', [SupplierPaymentController::class, 'cancel'])->name('supplier-payments.cancel');

    Route::get('accounts-payable', [SupplierPaymentController::class, 'accountsPayable'])->name('accounts-payable');

    Route::get('client-notifications', [ClientNotificationController::class, 'index'])->name('client-notifications.index');

    Route::get('client-notifications/{clientNotification}', [ClientNotificationController::class, 'show'])->name('client-notifications.show');

    Route::post('client-notifications/{clientNotification}/resend', [ClientNotificationController::class, 'resend'])->name('client-notifications.resend');

    Route::get('clients/{client}/notifications', [ClientNotificationController::class, 'clientNotifications'])->name('clients.notifications.index');

    Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

    Route::get('audit-logs/{auditLog}', [AuditLogController::class, 'show'])->name('audit-logs.show');

    // Bandeja interna del usuario autenticado (sin permisos: solo sus avisos).
    Route::get('me/notifications', [UserNotificationController::class, 'index'])->name('me.notifications.index');

    Route::post('me/notifications/read-all', [UserNotificationController::class, 'markAllAsRead'])->name('me.notifications.read-all');

    Route::patch('me/notifications/{notification}/read', [UserNotificationController::class, 'markAsRead'])->name('me.notifications.read');

    // Preferencias visuales del usuario autenticado (sin permisos: solo las suyas).
    Route::get('me/preferences', [UserPreferenceController::class, 'show'])->name('me.preferences.show');

    Route::patch('me/preferences', [UserPreferenceController::class, 'update'])->name('me.preferences.update');

    Route::delete('me/preferences', [UserPreferenceController::class, 'destroy'])->name('me.preferences.destroy');

    Route::get('system-settings/workshop', [SystemSettingController::class, 'workshop'])->name('system-settings.workshop.show');

    Route::patch('system-settings/workshop', [SystemSettingController::class, 'updateWorkshop'])->name('system-settings.workshop.update');

    Route::post('system-settings/logo', [SystemSettingController::class, 'uploadLogo'])->name('system-settings.logo.update');

    Route::delete('system-settings/logo', [SystemSettingController::class, 'deleteLogo'])->name('system-settings.logo.destroy');

    Route::post('system-settings/favicon', [SystemSettingController::class, 'uploadFavicon'])->name('system-settings.favicon.update');

    Route::delete('system-settings/favicon', [SystemSettingController::class, 'deleteFavicon'])->name('system-settings.favicon.destroy');

});
