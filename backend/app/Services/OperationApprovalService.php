<?php

namespace App\Services;

use App\Enums\OperationApprovalStatus;
use App\Enums\SensitiveOperation;
use App\Exceptions\OperationApprovalException;
use App\Models\CardSettlement;
use App\Models\OperationApproval;
use App\Models\PaymentBatchSettlement;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Decisión sobre las solicitudes de operaciones sensibles (SEG-04, reglas de negocio 6.40): aprobar ejecuta la
 * operación con lo que pidió el solicitante; rechazar y retirar no tocan el documento.
 */
class OperationApprovalService
{
    public function __construct(
        protected InvoiceService $invoices,
        protected PaymentService $payments,
        protected CreditNoteService $creditNotes,
        protected InvoiceWithholdingService $withholdings,
        protected InternalNotificationService $notifications,
        protected CashSessionService $cashSessions,
        protected PaymentSettlementService $settlements,
        protected CardSettlementService $cardSettlements,
        protected PaymentBatchService $paymentBatches,
        protected PaymentBatchSettlementService $batchSettlements,
        protected ClientCreditService $clientCredits
    ) {}

    public function load(OperationApproval $approval): OperationApproval
    {
        return $approval->load(['requester', 'decider', 'approvable']);
    }

    /**
     * Aprueba y ejecuta la operación. Si el documento ya no la admite (por ejemplo, la factura recibió un pago), la
     * transacción se deshace, responde el error del documento y la solicitud sigue pendiente para rechazarla.
     */
    public function approve(OperationApproval $approval, User $approver): OperationApproval
    {
        return DB::transaction(function () use ($approval, $approver) {
            $approval = $this->lockPendingForDecision($approval, $approver);

            $this->execute($approval, $approver);

            $approval->update([
                'status' => OperationApprovalStatus::APPROVED,
                'decided_by' => $approver->id,
                'decided_at' => now(),
            ]);

            $this->notifications->operationApprovalDecided($approval);

            return $this->load($approval);
        });
    }

    public function reject(OperationApproval $approval, User $approver, string $notes): OperationApproval
    {
        return DB::transaction(function () use ($approval, $approver, $notes) {
            $approval = $this->lockPendingForDecision($approval, $approver);

            $approval->update([
                'status' => OperationApprovalStatus::REJECTED,
                'decided_by' => $approver->id,
                'decided_at' => now(),
                'decision_notes' => $notes,
            ]);

            $this->undoPendingDocument($approval);

            $this->notifications->operationApprovalDecided($approval);

            return $this->load($approval);
        });
    }

    /**
     * El solicitante retira su solicitud pendiente (P-3).
     */
    public function withdraw(OperationApproval $approval, User $user): OperationApproval
    {
        return DB::transaction(function () use ($approval, $user) {
            $approval = $this->lockPending($approval);

            if ($approval->requested_by !== $user->id) {
                throw new OperationApprovalException(
                    'Solo quien pidió la operación puede retirar la solicitud.',
                    403,
                    'FORBIDDEN'
                );
            }

            $approval->update([
                'status' => OperationApprovalStatus::WITHDRAWN,
                'decided_by' => $user->id,
                'decided_at' => now(),
            ]);

            $this->undoPendingDocument($approval);

            return $this->load($approval);
        });
    }

    private function lockPending(OperationApproval $approval): OperationApproval
    {
        $approval = OperationApproval::whereKey($approval->id)->lockForUpdate()->firstOrFail();

        if ($approval->status !== OperationApprovalStatus::PENDING) {
            throw new OperationApprovalException(
                "La solicitud ya está {$this->statusText($approval->status)}.",
                409,
                'OPERATION_APPROVAL_NOT_PENDING'
            );
        }

        return $approval;
    }

    private function lockPendingForDecision(OperationApproval $approval, User $approver): OperationApproval
    {
        $approval = $this->lockPending($approval);

        if (! $approver->can($approval->operation->approvePermission())) {
            throw new OperationApprovalException('No tiene permiso para decidir esta solicitud.', 403, 'FORBIDDEN');
        }

        // Nadie decide su propia solicitud, ni para aprobarla ni para rechazarla.
        if ($approval->requested_by === $approver->id) {
            throw new OperationApprovalException(
                'No puede aprobar ni rechazar su propia solicitud: debe decidirla otro usuario.',
                403,
                'OPERATION_APPROVAL_SELF'
            );
        }

        return $approval;
    }

    /**
     * La traza del documento queda a nombre del solicitante, que es quien decidió anular (P-2); el aprobador queda
     * en la solicitud.
     */
    private function execute(OperationApproval $approval, User $approver): Model
    {
        $document = $approval->approvable()->firstOrFail();
        $requester = $approval->requester()->firstOrFail();

        return match ($approval->operation) {
            SensitiveOperation::INVOICE_CANCEL => $this->invoices->cancel($document, $approval->reason, $requester, $approval->reason_code, $approval),
            SensitiveOperation::PAYMENT_CANCEL => $this->payments->cancel($document, $approval->reason, $requester, $approval->reason_code, $approval),
            SensitiveOperation::CREDIT_NOTE_CANCEL => $this->creditNotes->cancel($document, $approval->reason, $requester, $approval->reason_code, $approval),
            SensitiveOperation::WITHHOLDING_CANCEL => $this->withholdings->cancel($document, $approval->reason, $requester, $approval->reason_code, $approval),
            SensitiveOperation::CASH_SESSION_DIFFERENCE => $this->cashSessions->completeApprovedClose($document),
            // CON-02b (Q-1): la misma operación vale para una acreditación, una liquidación de tarjeta y, desde CON-03, la
            // acreditación de un lote de pago.
            SensitiveOperation::SETTLEMENT_DIFFERENCE => match (true) {
                $document instanceof CardSettlement => $this->cardSettlements->completeApproved($document),
                $document instanceof PaymentBatchSettlement => $this->batchSettlements->completeApproved($document),
                default => $this->settlements->completeApproved($document),
            },
            SensitiveOperation::PAYMENT_BATCH_CANCEL => $this->paymentBatches->cancel($document, $approval->reason, $requester, $approval->reason_code, $approval),
            // COB-07: la devolución queda registrada con el aprobador como quien la autorizó (C2-D04); la baja, a nombre
            // de quien la pidió.
            SensitiveOperation::CLIENT_REFUND => $this->clientCredits->completeApprovedRefund($document, $approver),
            SensitiveOperation::CLIENT_CREDIT_CANCEL => $this->clientCredits->writeOff($document, $approval->reason, $requester, $approval),
        };
    }

    /**
     * Rechazado o retirado el cierre con diferencia, la sesión de caja vuelve a abrirse para contar de nuevo (COB-04,
     * P-2); la acreditación con diferencia se anula y el cobro vuelve a pendientes (CON-02a); la devolución queda no
     * aprobada y su importe vuelve al saldo a favor (COB-07). Las demás operaciones no tocan el documento.
     */
    private function undoPendingDocument(OperationApproval $approval): void
    {
        match ($approval->operation) {
            SensitiveOperation::CASH_SESSION_DIFFERENCE => $this->cashSessions->reopenAfterDecision($approval->approvable()->firstOrFail()),
            SensitiveOperation::SETTLEMENT_DIFFERENCE => $this->dropSettlement($approval->approvable()->firstOrFail(), $approval),
            SensitiveOperation::CLIENT_REFUND => $this->clientCredits->dropRefundAfterDecision($approval->approvable()->firstOrFail(), $approval),
            default => null,
        };
    }

    /**
     * Diferencia rechazada o retirada: se anula la acreditación, o la liquidación de tarjeta con todas sus líneas
     * (CON-02b), y los cobros vuelven a pendientes.
     */
    private function dropSettlement(Model $document, OperationApproval $approval): void
    {
        match (true) {
            $document instanceof CardSettlement => $this->cardSettlements->dropAfterDecision($document, $approval),
            $document instanceof PaymentBatchSettlement => $this->batchSettlements->dropAfterDecision($document, $approval),
            default => $this->settlements->dropAfterDecision($document, $approval),
        };
    }

    private function statusText(OperationApprovalStatus $status): string
    {
        return mb_strtolower($status->label());
    }
}
