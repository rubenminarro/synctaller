<?php

namespace App\Services;

use App\Enums\CancellationReasonCode;
use App\Enums\CashSessionStatus;
use App\Enums\ClientCreditOrigin;
use App\Enums\ClientCreditStatus;
use App\Enums\ClientRefundStatus;
use App\Enums\DocumentSeries;
use App\Enums\InvoiceStatus;
use App\Enums\OperationApprovalStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SensitiveOperation;
use App\Exceptions\CashException;
use App\Exceptions\ClientCreditException;
use App\Exceptions\InvoiceException;
use App\Models\CashSession;
use App\Models\ClientCredit;
use App\Models\ClientCreditApplication;
use App\Models\ClientRefund;
use App\Models\Invoice;
use App\Models\InvoiceCreditNote;
use App\Models\OperationApproval;
use App\Models\PaymentBatch;
use App\Models\User;
use App\Support\Decimal;
use App\Support\Format;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Saldos a favor del cliente, sus aplicaciones a facturas y sus devoluciones (COB-07 y COB-09, reglas de negocio 6.53,
 * docs/diseno-cob-saldos.md). Tres operaciones distintas y sin automatismos: el saldo nace con su origen (una nota de
 * crédito que supera el saldo de la factura o el remanente de un lote), se aplica a mano indicando la factura y se
 * devuelve como un egreso real.
 *
 * Orden de bloqueo (regla 25): factura → saldo a favor → serie de códigos al aplicar; factura → aplicación → saldo a
 * favor al anular la aplicación; saldo a favor → devolución → sesión de caja → serie al devolver o anular la
 * devolución; factura → nota de crédito → saldo a favor con el origen. Ningún camino va del saldo a favor a la factura.
 */
class ClientCreditService
{
    public const RELATIONS = [
        'client',
        'creditNote',
        'sourceInvoice',
        'paymentBatch',
        'applications.invoice',
        'applications.creator',
        'applications.canceller',
        'refunds.bankAccount',
        'refunds.cashSession.register',
        'refunds.cancelCashSession.register',
        'refunds.approver',
        'refunds.creator',
        'refunds.canceller',
        'refunds.pendingApproval.requester',
        'creator',
        'canceller',
        'writer',
        'pendingApproval.requester',
    ];

    public function __construct(
        protected DocumentSequenceService $documentSequences,
        protected OperationPolicyService $policies,
        protected CashSessionService $cashSessions,
        protected PaymentSettlementService $settlements
    ) {}

    public function load(ClientCredit $credit): ClientCredit
    {
        return $credit->refresh()->load(self::RELATIONS);
    }

    /**
     * COB-09 (regla 2): la parte de la nota de crédito que supera el saldo de la factura. Se llama dentro de la
     * transacción de la nota, con la factura y la nota ya bloqueadas.
     */
    public function createFromCreditNote(Invoice $invoice, InvoiceCreditNote $creditNote, string $amount, User $user): ClientCredit
    {
        return $this->documentSequences->create(DocumentSeries::CLIENT_CREDIT, fn (string $code) => ClientCredit::create([
            'code' => $code,
            'client_id' => $invoice->client_id,
            'origin' => ClientCreditOrigin::CREDIT_NOTE,
            'invoice_credit_note_id' => $creditNote->id,
            'source_invoice_id' => $invoice->id,
            // COB-08 (regla 6, C1-D03): el saldo que nace de un anticipo solo se aplica a la misma OT.
            'work_order_id' => $invoice->isAdvance() ? $invoice->work_order_id : null,
            'credit_date' => $creditNote->issue_date,
            'amount' => $amount,
            'status' => ClientCreditStatus::REGISTERED,
            'created_by' => $user->id,
        ]));
    }

    /**
     * C4-D05 (regla 4): el remanente de un lote de pago, a nombre de su pagador. Dentro de la transacción del lote.
     */
    public function createFromBatch(PaymentBatch $batch, string $amount, User $user): ClientCredit
    {
        return $this->documentSequences->create(DocumentSeries::CLIENT_CREDIT, fn (string $code) => ClientCredit::create([
            'code' => $code,
            'client_id' => $batch->client_id,
            'origin' => ClientCreditOrigin::PAYMENT_BATCH,
            'payment_batch_id' => $batch->id,
            'credit_date' => $batch->batch_date,
            'amount' => $amount,
            'status' => ClientCreditStatus::REGISTERED,
            'created_by' => $user->id,
        ]));
    }

    /**
     * El saldo a favor vigente que nació del origen, bloqueado, si todavía se puede anular con él (regla 13). Con uso
     * (una aplicación o una devolución vigente, o una baja) el origen no se anula: responde `$usedCode`. Se llama con el
     * origen ya bloqueado y antes de pedir la aprobación de su anulación (SEG-04).
     */
    public function lockForOriginCancellation(?ClientCredit $credit, string $usedCode, string $origin): ?ClientCredit
    {
        if ($credit === null) {
            return null;
        }

        $credit = $this->lockCredit($credit->id);

        if ($credit->status !== ClientCreditStatus::REGISTERED) {
            return null;
        }

        if ($credit->isUsed()) {
            throw new ClientCreditException(
                "{$origin} dio origen al saldo a favor {$credit->code}, que ya tiene aplicaciones, devoluciones o una baja: anúlelas antes.",
                409,
                $usedCode
            );
        }

        return $credit;
    }

    /**
     * Anula el saldo a favor junto con su origen (regla 13), ya bloqueado por `lockForOriginCancellation`.
     */
    public function cancelWithOrigin(?ClientCredit $credit, string $reason, User $user, ?CancellationReasonCode $reasonCode): void
    {
        if ($credit === null) {
            return;
        }

        $credit->update([
            'status' => ClientCreditStatus::CANCELLED,
            'cancelled_at' => now(),
            'cancelled_by' => $user->id,
            'cancellation_reason' => $reason,
            'cancellation_reason_code' => $reasonCode,
        ]);
    }

    /**
     * Regla 14: el cobro, la retención o la aplicación de una factura que dio origen a un saldo a favor vigente no se
     * anula: la factura quedaría debiendo y el dinero, aplicado o devuelto igual. Con la factura ya bloqueada.
     */
    public static function ensureNoGeneratedCredit(Invoice $invoice): void
    {
        $credit = ClientCredit::registered()->where('source_invoice_id', $invoice->id)->orderBy('id')->sharedLock()->first();

        if ($credit !== null) {
            throw new InvoiceException(
                "La factura {$invoice->number} dio origen al saldo a favor {$credit->code}: primero se anula la nota de crédito que lo generó.",
                409,
                'INVOICE_HAS_CLIENT_CREDIT'
            );
        }
    }

    /**
     * Aplica el saldo a favor a una factura (reglas 6 y 7).
     *
     * @param  array{invoice_id: int, amount: int|string, application_date?: string|null, notes?: string|null}  $data
     */
    public function apply(ClientCredit $credit, array $data, User $user): ClientCreditApplication
    {
        return DB::transaction(function () use ($credit, $data, $user) {
            $invoice = Invoice::whereKey($data['invoice_id'])->lockForUpdate()->firstOrFail();
            $credit = $this->lockCredit($credit->id);

            $available = $this->ensureAvailable($credit);

            if ($invoice->status !== InvoiceStatus::ISSUED) {
                throw new ClientCreditException("La factura {$this->label($invoice)} está {$invoice->status->label()}: solo se aplica a una emitida.", 422, 'INVOICE_NOT_PAYABLE');
            }

            if ($invoice->client_id !== $credit->client_id) {
                throw new ClientCreditException(
                    "La factura {$invoice->number} es de {$invoice->customer_name}: el saldo a favor {$credit->code} solo se aplica a facturas de su titular.",
                    422,
                    'CLIENT_CREDIT_OTHER_CLIENT'
                );
            }

            // C1-D03: el saldo que nació de una factura de anticipo se aplica solo a su OT.
            if ($credit->work_order_id !== null && $invoice->work_order_id !== $credit->work_order_id) {
                throw new ClientCreditException(
                    "El saldo a favor {$credit->code} nació de un anticipo: solo se aplica a facturas de la misma orden de trabajo.",
                    422,
                    'CLIENT_CREDIT_OTHER_OPERATION'
                );
            }

            $amount = Decimal::of($data['amount'], 2);

            if (bccomp($amount, $available, 2) > 0) {
                throw new ClientCreditException(
                    'El importe ('.Format::money($amount).") supera lo disponible del saldo a favor {$credit->code} (".Format::money($available).').',
                    422,
                    'CLIENT_CREDIT_EXCEEDS_AVAILABLE'
                );
            }

            $balance = $invoice->balance();

            if (bccomp($amount, $balance, 2) > 0) {
                throw new ClientCreditException(
                    'El importe ('.Format::money($amount).") supera el saldo de la factura {$invoice->number} (".Format::money($balance).').',
                    422,
                    'CLIENT_CREDIT_EXCEEDS_BALANCE'
                );
            }

            $date = Carbon::parse($data['application_date'] ?? now())->toDateString();

            if ($date < $credit->credit_date->toDateString() || $date < $invoice->issue_date->toDateString()) {
                throw new ClientCreditException(
                    'La fecha de la aplicación no puede ser anterior a la del saldo a favor ('.$credit->credit_date->format('d/m/Y').') ni a la emisión de la factura ('.$invoice->issue_date->format('d/m/Y').').',
                    422,
                    'CLIENT_CREDIT_DATE_INVALID'
                );
            }

            $application = $this->documentSequences->create(DocumentSeries::CREDIT_APPLICATION, fn (string $code) => ClientCreditApplication::create([
                'code' => $code,
                'client_credit_id' => $credit->id,
                'invoice_id' => $invoice->id,
                'application_date' => $date,
                'amount' => $amount,
                'notes' => $data['notes'] ?? null,
                'status' => PaymentStatus::REGISTERED,
                'created_by' => $user->id,
            ]));

            return $application->load(['invoice', 'credit', 'creator']);
        });
    }

    /**
     * Anula una aplicación (regla 8): el importe vuelve al saldo a favor y a la factura.
     */
    public function cancelApplication(ClientCreditApplication $application, string $reason, User $user, ?CancellationReasonCode $reasonCode = null): ClientCreditApplication
    {
        return DB::transaction(function () use ($application, $reason, $user, $reasonCode) {
            $invoice = Invoice::whereKey($application->invoice_id)->lockForUpdate()->firstOrFail();
            $application = ClientCreditApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            ClientCredit::whereKey($application->client_credit_id)->lockForUpdate()->firstOrFail();

            if ($application->status !== PaymentStatus::REGISTERED) {
                throw new ClientCreditException('La aplicación ya está anulada.', 422, 'CLIENT_CREDIT_APPLICATION_NOT_CANCELLABLE');
            }

            self::ensureNoGeneratedCredit($invoice);

            $application->update([
                'status' => PaymentStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancellation_reason' => $reason,
                'cancellation_reason_code' => $reasonCode,
            ]);

            return $application->load(['invoice', 'credit', 'creator', 'canceller']);
        });
    }

    /**
     * Devuelve dinero del saldo a favor (reglas 9 a 11) o, si la política `client_refund` lo pide (SEG-04), deja la
     * devolución en aprobación y devuelve la solicitud. En efectivo exige siempre una sesión abierta (P-4).
     *
     * @param  array{amount: int|string, method: string, refund_date?: string|null, bank_account_id?: int|null, reference?: string|null, reason: string, cash_session_id?: int|null}  $data
     */
    public function refund(ClientCredit $credit, array $data, User $user): ClientRefund|OperationApproval
    {
        return DB::transaction(function () use ($credit, $data, $user) {
            $credit = $this->lockCredit($credit->id);
            $available = $this->ensureAvailable($credit);
            $amount = Decimal::of($data['amount'], 2);

            if (bccomp($amount, $available, 2) > 0) {
                throw new ClientCreditException(
                    'El importe ('.Format::money($amount).") supera lo disponible del saldo a favor {$credit->code} (".Format::money($available).').',
                    422,
                    'CLIENT_CREDIT_EXCEEDS_AVAILABLE'
                );
            }

            $date = Carbon::parse($data['refund_date'] ?? now())->toDateString();

            if ($date < $credit->credit_date->toDateString()) {
                throw new ClientCreditException(
                    'La fecha de la devolución no puede ser anterior a la del saldo a favor ('.$credit->credit_date->format('d/m/Y').').',
                    422,
                    'CLIENT_CREDIT_DATE_INVALID'
                );
            }

            $method = PaymentMethod::from($data['method']);
            $isCash = $method === PaymentMethod::CASH;
            $account = $isCash ? null : $this->settlements->activeAccount((int) $data['bank_account_id']);
            $session = $this->cashSession($user, isset($data['cash_session_id']) ? (int) $data['cash_session_id'] : null, $isCash);

            $refund = $this->documentSequences->create(DocumentSeries::CLIENT_REFUND, fn (string $code) => ClientRefund::create([
                'code' => $code,
                'client_credit_id' => $credit->id,
                'refund_date' => $date,
                'amount' => $amount,
                'method' => $method,
                'bank_account_id' => $account?->id,
                'reference' => $isCash ? null : ($data['reference'] ?? null),
                'reason' => $data['reason'],
                'cash_session_id' => $session?->id,
                'status' => ClientRefundStatus::REGISTERED,
                'created_by' => $user->id,
            ]));

            if ($approval = $this->policies->requestIfRequired(SensitiveOperation::CLIENT_REFUND, $refund, $data['reason'], null, $user, $session?->id)) {
                $refund->update(['status' => ClientRefundStatus::AWAITING_APPROVAL]);

                return $approval;
            }

            return $this->loadRefund($refund);
        });
    }

    /**
     * Aprobada la devolución (SEG-04): queda registrada, a nombre de quien la pidió, con el aprobador como quien la
     * autorizó (C2-D04). En efectivo, su sesión tiene que seguir abierta: el dinero sale en esa caja.
     */
    public function completeApprovedRefund(ClientRefund $refund, User $approver): ClientRefund
    {
        $credit = $this->lockCredit($refund->client_credit_id);
        $refund = ClientRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();

        if ($refund->status !== ClientRefundStatus::AWAITING_APPROVAL) {
            throw new ClientCreditException('La devolución no está pendiente de aprobación.', 409, 'CLIENT_REFUND_NOT_CANCELLABLE');
        }

        if ($credit->status !== ClientCreditStatus::REGISTERED) {
            throw $this->notAvailable($credit);
        }

        if ($refund->cash_session_id !== null) {
            $session = CashSession::with('register')->whereKey($refund->cash_session_id)->lockForUpdate()->firstOrFail();

            if ($session->status !== CashSessionStatus::OPEN) {
                throw new CashException(
                    "La caja {$session->register->name}, elegida al pedir la devolución, ya no está abierta: retire la solicitud y vuelva a pedirla.",
                    409,
                    'CASH_SESSION_NOT_OPEN'
                );
            }
        }

        $refund->update(['status' => ClientRefundStatus::REGISTERED, 'approved_by' => $approver->id]);

        return $refund;
    }

    /**
     * Rechazada o retirada la devolución: el dinero nunca salió y el importe vuelve a estar disponible.
     */
    public function dropRefundAfterDecision(ClientRefund $refund, OperationApproval $approval): void
    {
        ClientCredit::whereKey($refund->client_credit_id)->lockForUpdate()->firstOrFail();
        $refund = ClientRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();

        if ($refund->status !== ClientRefundStatus::AWAITING_APPROVAL) {
            return;
        }

        $refund->update([
            'status' => ClientRefundStatus::REJECTED,
            'rejection_reason' => $approval->status === OperationApprovalStatus::WITHDRAWN
                ? 'Solicitud de aprobación retirada por quien la pidió.'
                : "Devolución no aprobada: {$approval->decision_notes}",
        ]);
    }

    /**
     * Anula una devolución registrada (regla 12): el importe vuelve al saldo a favor. En efectivo, el dinero vuelve a la
     * caja: a su sesión si sigue abierta o, si ya cerró, a una abierta de quien anula (COB-04, D-07d).
     */
    public function cancelRefund(ClientRefund $refund, string $reason, User $user, ?CancellationReasonCode $reasonCode = null, ?int $cashSessionId = null): ClientRefund
    {
        return DB::transaction(function () use ($refund, $reason, $user, $reasonCode, $cashSessionId) {
            ClientCredit::whereKey($refund->client_credit_id)->lockForUpdate()->firstOrFail();
            $refund = ClientRefund::whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($refund->status !== ClientRefundStatus::REGISTERED) {
                throw new ClientCreditException(
                    $refund->status === ClientRefundStatus::AWAITING_APPROVAL
                        ? 'La devolución espera su aprobación: se decide o se retira la solicitud.'
                        : 'La devolución no está registrada: no se anula.',
                    422,
                    'CLIENT_REFUND_NOT_CANCELLABLE'
                );
            }

            $isCash = $refund->method === PaymentMethod::CASH;
            $session = $this->cashSessions->forCancellation($refund->cash_session_id, $user, $cashSessionId, $isCash);

            if ($isCash && $session === null) {
                throw $this->cashRequired();
            }

            $refund->update([
                'status' => ClientRefundStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancellation_reason' => $reason,
                'cancellation_reason_code' => $reasonCode,
                'cancel_cash_session_id' => $session?->id,
            ]);

            return $this->loadRefund($refund);
        });
    }

    /**
     * Baja administrativa del disponible (regla 15), o, si la política `client_credit_cancel` lo pide (SEG-04), la
     * solicitud. No toca la factura de origen. `$approved` es la solicitud ya aprobada que se ejecuta: la baja queda a
     * nombre de quien la pidió.
     */
    public function writeOff(ClientCredit $credit, string $reason, User $user, ?OperationApproval $approved = null): ClientCredit|OperationApproval
    {
        return DB::transaction(function () use ($credit, $reason, $user, $approved) {
            $credit = $this->lockCredit($credit->id);

            if ($credit->written_off_at !== null) {
                throw new ClientCreditException("El saldo a favor {$credit->code} ya se dio de baja.", 422, 'CLIENT_CREDIT_NOT_AVAILABLE');
            }

            $available = $this->ensureAvailable($credit);

            if ($approved === null
                && ($request = $this->policies->requestIfRequired(SensitiveOperation::CLIENT_CREDIT_CANCEL, $credit, $reason, null, $user))) {
                return $request;
            }

            $credit->update([
                'written_off_amount' => $available,
                'written_off_at' => now(),
                'written_off_by' => $user->id,
                'written_off_reason' => $reason,
            ]);

            return $this->load($credit);
        });
    }

    public function loadRefund(ClientRefund $refund): ClientRefund
    {
        return $refund->refresh()->load([
            'credit.client', 'bankAccount', 'cashSession.register', 'cancelCashSession.register', 'approver', 'creator', 'canceller',
            'pendingApproval.requester',
        ]);
    }

    /**
     * Bloquea el saldo a favor y carga sus aplicaciones y devoluciones con lectura bloqueante. En MySQL (REPEATABLE
     * READ) una lectura común usa la foto de la transacción: si antes hubo otra lectura, no vería la aplicación que otro
     * proceso confirmó mientras se esperaba el bloqueo, y lo disponible o el uso saldrían viejos.
     */
    private function lockCredit(int $id): ClientCredit
    {
        $credit = ClientCredit::whereKey($id)->lockForUpdate()->firstOrFail();
        $credit->setRelation('applications', $credit->applications()->lockForUpdate()->get());
        $credit->setRelation('refunds', $credit->refunds()->lockForUpdate()->get());

        return $credit;
    }

    /**
     * Lo disponible del saldo a favor, o el error si está anulado o en cero.
     */
    private function ensureAvailable(ClientCredit $credit): string
    {
        $available = $credit->available();

        if ($credit->status !== ClientCreditStatus::REGISTERED || bccomp($available, '0', 2) <= 0) {
            throw $this->notAvailable($credit);
        }

        return $available;
    }

    private function notAvailable(ClientCredit $credit): ClientCreditException
    {
        return new ClientCreditException(
            $credit->status === ClientCreditStatus::CANCELLED
                ? "El saldo a favor {$credit->code} está anulado."
                : "El saldo a favor {$credit->code} no tiene disponible.",
            422,
            'CLIENT_CREDIT_NOT_AVAILABLE'
        );
    }

    /**
     * La caja de la devolución (regla 10): en efectivo, siempre una sesión abierta del usuario, aunque el ajuste del
     * taller no la exija para cobrar (P-4); en otro medio, la abierta si hay una, para el resumen por medio.
     */
    private function cashSession(User $user, ?int $sessionId, bool $isCash): ?CashSession
    {
        $session = $this->cashSessions->resolveFor($user, $sessionId, $isCash);

        if ($isCash && $session === null) {
            throw $this->cashRequired();
        }

        return $session;
    }

    private function cashRequired(): CashException
    {
        return new CashException(
            'Una devolución en efectivo sale de una caja: abra una caja en la que esté autorizado.',
            422,
            'CASH_SESSION_REQUIRED'
        );
    }

    private function label(Invoice $invoice): string
    {
        return $invoice->number ?? "#{$invoice->id}";
    }
}
