<?php

namespace App\Services;

use App\Enums\CancellationReasonCode;
use App\Enums\CardSettlementStatus;
use App\Enums\OperationApprovalStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentSettlementStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReconciliationMovementType;
use App\Enums\SensitiveOperation;
use App\Exceptions\PaymentSettlementException;
use App\Models\CardProcessor;
use App\Models\CardSettlement;
use App\Models\Invoice;
use App\Models\OperationApproval;
use App\Models\Payment;
use App\Models\PaymentSettlement;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Liquidaciones de tarjeta de las procesadoras (CON-02b, reglas de negocio 6.49, reglas 9 a 12 de
 * docs/diseno-con-02.md). Una liquidación acredita varios cobros con tarjeta, cada uno con su comisión y sus
 * retenciones; los totales y el neto esperado los calcula el backend. Nunca cambia los cobros ni el saldo de las
 * facturas (C3-D01).
 *
 * Bloqueo en el orden de la anulación del cobro: facturas → cobros → acreditaciones, las facturas y los cobros por id
 * ascendente, así dos liquidaciones con cobros en común y una anulación de cobro se esperan sin bloquearse entre sí.
 *
 * @phpstan-type Line array{payment_id: int, commission_amount: int|string, vat_withholding_amount: int|string, income_withholding_amount: int|string}
 */
class CardSettlementService
{
    public function __construct(
        protected OperationPolicyService $policies,
        protected PaymentSettlementService $settlements,
        protected BankReconciliationService $reconciliations
    ) {}

    /**
     * Totales sin guardar (P-7): las mismas comprobaciones que el registro, sin bloqueos.
     *
     * @return array{gross_amount: string, commission_amount: string, commission_vat_amount: string, vat_withholding_amount: string, income_withholding_amount: string, expected_net_amount: string, credited_amount: string|null, difference_amount: string|null, lines: array<int, array{payment_id: int, amount: string, net_amount: string}>}
     */
    public function preview(array $data): array
    {
        $payments = $this->settleablePayments($this->paymentIds($data), lock: false);
        $totals = $this->totals($data, $payments);

        if (isset($data['credited_on'])) {
            $this->ensureDateAfterPayments(Carbon::parse($data['credited_on'])->startOfDay(), $payments);
        }

        $credited = isset($data['credited_amount']) ? bcadd((string) $data['credited_amount'], '0', 2) : null;

        return [
            ...array_diff_key($totals, ['lines' => true]),
            'credited_amount' => $credited,
            'difference_amount' => $credited === null ? null : bcsub($credited, $totals['expected_net_amount'], 2),
            'lines' => array_map(fn (array $line) => [
                'payment_id' => $line['payment_id'],
                'amount' => $line['amount'],
                'net_amount' => $line['net_amount'],
            ], $totals['lines']),
        ];
    }

    /**
     * Registra la liquidación y acredita todos sus cobros (reglas 9 a 11). Con diferencia, si la política lo pide
     * (SEG-04, Q-1: la misma `settlement_difference` de las transferencias), la liquidación y sus líneas quedan
     * `awaiting_approval` y se devuelve la solicitud.
     */
    public function register(array $data, User $user): CardSettlement|OperationApproval
    {
        return DB::transaction(function () use ($data, $user) {
            $processor = $this->activeProcessor((int) $data['card_processor_id']);
            $account = $this->settlements->activeAccount((int) $data['bank_account_id']);
            $payments = $this->settleablePayments($this->paymentIds($data), lock: true);
            $creditedOn = Carbon::parse($data['credited_on'])->startOfDay();
            $this->ensureDateAfterPayments($creditedOn, $payments);

            $documentNumber = trim((string) $data['document_number']);
            $this->ensureNumberIsFree($processor, $documentNumber);

            $totals = $this->totals($data, $payments);
            $credited = bcadd((string) $data['credited_amount'], '0', 2);
            $difference = bcsub($credited, $totals['expected_net_amount'], 2);
            $reason = trim((string) ($data['difference_reason'] ?? ''));
            $hasDifference = bccomp($difference, '0', 2) !== 0;

            if ($hasDifference && $reason === '') {
                throw ValidationException::withMessages([
                    'difference_reason' => 'Lo acreditado no coincide con el neto esperado de la liquidación: el motivo de la diferencia es obligatorio.',
                ]);
            }

            try {
                $settlement = CardSettlement::create([
                    'card_processor_id' => $processor->id,
                    'bank_account_id' => $account->id,
                    'document_number' => $documentNumber,
                    'open_document_number' => $documentNumber,
                    'stamp_number' => trim((string) $data['stamp_number']),
                    'document_date' => $data['document_date'],
                    'credited_on' => $creditedOn->toDateString(),
                    ...array_diff_key($totals, ['lines' => true]),
                    'credited_amount' => $credited,
                    'difference_amount' => $difference,
                    'difference_reason' => $hasDifference ? $reason : null,
                    'notes' => $data['notes'] ?? null,
                    'status' => CardSettlementStatus::REGISTERED,
                    'created_by' => $user->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->duplicated($processor, $documentNumber);
            }

            foreach ($totals['lines'] as $line) {
                $this->settlements->createOpen([
                    'payment_id' => $line['payment_id'],
                    'card_settlement_id' => $settlement->id,
                    'open_payment_id' => $line['payment_id'],
                    'status' => PaymentSettlementStatus::CONFIRMED,
                    'bank_account_id' => $account->id,
                    'credited_on' => $creditedOn->toDateString(),
                    'credited_amount' => $line['net_amount'],
                    'bank_charges' => '0.00',
                    'commission_amount' => $line['commission_amount'],
                    'vat_withholding_amount' => $line['vat_withholding_amount'],
                    'income_withholding_amount' => $line['income_withholding_amount'],
                    // La diferencia de la liquidación queda en la cabecera (sección 4 del diseño).
                    'difference_amount' => '0.00',
                    'created_by' => $user->id,
                ]);
            }

            if ($hasDifference
                && ($approval = $this->policies->requestIfRequired(SensitiveOperation::SETTLEMENT_DIFFERENCE, $settlement, $reason, null, $user))) {
                $settlement->update(['status' => CardSettlementStatus::AWAITING_APPROVAL]);
                $this->updateLines($settlement, ['status' => PaymentSettlementStatus::AWAITING_APPROVAL]);

                return $approval;
            }

            return $this->load($settlement);
        });
    }

    /**
     * Anula la liquidación con todas sus líneas: los cobros vuelven a pendientes y el número queda libre para cargarla
     * de nuevo (regla 12). Solo administrador (P-4).
     */
    public function cancel(CardSettlement $settlement, string $reason, User $user, ?CancellationReasonCode $reasonCode = null): CardSettlement
    {
        return DB::transaction(function () use ($settlement, $reason, $user, $reasonCode) {
            $settlement = $this->lockWithPayments($settlement);

            if ($settlement->status !== CardSettlementStatus::REGISTERED) {
                throw new PaymentSettlementException(
                    $settlement->status === CardSettlementStatus::AWAITING_APPROVAL
                        ? 'La liquidación espera la aprobación de su diferencia: primero se decide o se retira la solicitud.'
                        : 'La liquidación ya está anulada.',
                    409,
                    'SETTLEMENT_NOT_CANCELLABLE'
                );
            }

            // CON-04, regla 13: conciliada en una conciliación vigente, primero se desmarca o se anula la conciliación.
            $this->reconciliations->ensureNotReconciled(ReconciliationMovementType::CARD_SETTLEMENT, $settlement->id);

            $this->close($settlement, $user->id, $reason, $reasonCode);

            return $this->load($settlement);
        });
    }

    /**
     * Aprobada la diferencia (SEG-04): la liquidación queda registrada y sus cobros, acreditados.
     */
    public function completeApproved(CardSettlement $settlement): CardSettlement
    {
        $settlement = $this->lockWithPayments($settlement);

        if ($settlement->status !== CardSettlementStatus::AWAITING_APPROVAL) {
            throw new PaymentSettlementException(
                'La liquidación no tiene una diferencia pendiente de aprobación.',
                409,
                'SETTLEMENT_NOT_CANCELLABLE'
            );
        }

        $settlement->update(['status' => CardSettlementStatus::REGISTERED]);
        $this->updateLines($settlement, ['status' => PaymentSettlementStatus::CONFIRMED]);

        return $settlement;
    }

    /**
     * Rechazada o retirada la diferencia: la liquidación se anula con sus líneas y los cobros vuelven a pendientes,
     * para cargarla de nuevo con los datos correctos.
     */
    public function dropAfterDecision(CardSettlement $settlement, OperationApproval $approval): void
    {
        $settlement = $this->lockWithPayments($settlement);

        if ($settlement->status !== CardSettlementStatus::AWAITING_APPROVAL) {
            return;
        }

        $reason = $approval->status === OperationApprovalStatus::WITHDRAWN
            ? 'Solicitud de aprobación retirada por quien la pidió.'
            : "Diferencia no aprobada: {$approval->decision_notes}";

        $this->close($settlement, $approval->decided_by, $reason, null);
    }

    public function load(CardSettlement $settlement): CardSettlement
    {
        return $settlement->load([
            'processor',
            'bankAccount',
            'lines' => fn ($query) => $query->orderBy('payment_id'),
            'lines.payment.invoice',
            'documents.uploader',
            'creator',
            'canceller',
            'pendingApproval.requester',
            'reconciliationItem.reconciliation.bankAccount',
        ]);
    }

    private function close(CardSettlement $settlement, int $userId, string $reason, ?CancellationReasonCode $reasonCode): void
    {
        $cancellation = [
            'cancelled_at' => now(),
            'cancelled_by' => $userId,
            'cancellation_reason' => $reason,
            'cancellation_reason_code' => $reasonCode,
        ];

        $settlement->update(['status' => CardSettlementStatus::CANCELLED, 'open_document_number' => null, ...$cancellation]);
        $this->updateLines($settlement, ['status' => PaymentSettlementStatus::CANCELLED, 'open_payment_id' => null, ...$cancellation]);
    }

    /**
     * Una por una, no en masa: así cada línea deja su traza en la auditoría.
     */
    private function updateLines(CardSettlement $settlement, array $attributes): void
    {
        $settlement->lines()->orderBy('id')->get()->each(fn (PaymentSettlement $line) => $line->update($attributes));
    }

    /**
     * @return int[]
     */
    private function paymentIds(array $data): array
    {
        return array_map(fn (array $line) => (int) $line['payment_id'], $data['lines']);
    }

    /**
     * Los cobros de la liquidación, por id. Cada uno tiene que ser con tarjeta, estar registrado y sin acreditación
     * vigente (reglas 1 a 3 y 9). Con `lock`, bloquea las facturas y los cobros en orden de id.
     *
     * @param  int[]  $ids
     * @return Collection<int, Payment>
     */
    private function settleablePayments(array $ids, bool $lock): Collection
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        if ($lock) {
            $invoiceIds = Payment::whereKey($ids)->pluck('invoice_id')->unique()->sort()->values();
            Invoice::whereKey($invoiceIds)->orderBy('id')->lockForUpdate()->get();
        }

        $payments = Payment::whereKey($ids)
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get()
            ->keyBy('id');

        foreach ($ids as $id) {
            $payment = $payments->get($id);
            $label = $payment?->receipt_number ? "El cobro con recibo {$payment->receipt_number}" : "El cobro #{$id}";

            if ($payment === null || $payment->method !== PaymentMethod::CARD || $payment->status !== PaymentStatus::REGISTERED) {
                throw new PaymentSettlementException(
                    match (true) {
                        $payment === null => "{$label} no existe.",
                        $payment->status !== PaymentStatus::REGISTERED => "{$label} está anulado: no se acredita.",
                        default => "{$label} no es con tarjeta: se acredita por su cuenta, no con una liquidación de la procesadora.",
                    },
                    422,
                    'PAYMENT_NOT_SETTLEABLE'
                );
            }
        }

        // Sin bloqueo, como en PaymentSettlementService::lockSettleable: los cobros bloqueados ordenan a quienes los
        // acreditan, y la columna única `open_payment_id` frena lo que esta lectura no vea (`createOpen`).
        $settled = PaymentSettlement::whereIn('payment_id', $ids)
            ->open()
            ->orderBy('payment_id')
            ->value('payment_id');

        if ($settled !== null) {
            $payment = $payments->get($settled);

            throw new PaymentSettlementException(
                ($payment->receipt_number ? "El cobro con recibo {$payment->receipt_number}" : "El cobro #{$payment->id}")
                    .' ya tiene una acreditación vigente: para cambiarla, el administrador la anula y se carga de nuevo.',
                409,
                'PAYMENT_ALREADY_SETTLED'
            );
        }

        return $payments;
    }

    /**
     * Totales de la liquidación y neto de cada línea (reglas 9 y 10, Q-4). Comisión y retenciones de cada línea no
     * superan el cobro; el IVA de la comisión no supera la comisión total.
     *
     * @param  Collection<int, Payment>  $payments
     * @return array{gross_amount: string, commission_amount: string, commission_vat_amount: string, vat_withholding_amount: string, income_withholding_amount: string, expected_net_amount: string, lines: array<int, array{payment_id: int, amount: string, commission_amount: string, vat_withholding_amount: string, income_withholding_amount: string, net_amount: string}>}
     */
    private function totals(array $data, Collection $payments): array
    {
        $gross = $commission = $vatWithholding = $incomeWithholding = '0.00';
        $lines = [];
        $errors = [];

        foreach (array_values($data['lines']) as $index => $line) {
            $payment = $payments->get((int) $line['payment_id']);
            $amount = bcadd((string) $payment->amount, '0', 2);
            $lineCommission = bcadd((string) $line['commission_amount'], '0', 2);
            $lineVat = bcadd((string) ($line['vat_withholding_amount'] ?? 0), '0', 2);
            $lineIncome = bcadd((string) ($line['income_withholding_amount'] ?? 0), '0', 2);
            $deductions = bcadd(bcadd($lineCommission, $lineVat, 2), $lineIncome, 2);

            if (bccomp($deductions, $amount, 2) > 0) {
                $errors["lines.{$index}.commission_amount"] = 'La comisión y las retenciones no pueden superar el importe del cobro.';
            }

            $gross = bcadd($gross, $amount, 2);
            $commission = bcadd($commission, $lineCommission, 2);
            $vatWithholding = bcadd($vatWithholding, $lineVat, 2);
            $incomeWithholding = bcadd($incomeWithholding, $lineIncome, 2);

            $lines[] = [
                'payment_id' => $payment->id,
                'amount' => $amount,
                'commission_amount' => $lineCommission,
                'vat_withholding_amount' => $lineVat,
                'income_withholding_amount' => $lineIncome,
                'net_amount' => bcsub($amount, $deductions, 2),
            ];
        }

        $commissionVat = bcadd((string) ($data['commission_vat_amount'] ?? 0), '0', 2);

        if (bccomp($commissionVat, $commission, 2) > 0) {
            $errors['commission_vat_amount'] = 'El IVA de la comisión no puede superar la comisión total de la liquidación.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'gross_amount' => $gross,
            'commission_amount' => $commission,
            'commission_vat_amount' => $commissionVat,
            'vat_withholding_amount' => $vatWithholding,
            'income_withholding_amount' => $incomeWithholding,
            'expected_net_amount' => bcsub(bcsub(bcsub($gross, $commission, 2), $vatWithholding, 2), $incomeWithholding, 2),
            'lines' => $lines,
        ];
    }

    /**
     * La fecha de acreditación no es anterior a la de ningún cobro de la liquidación (sección 4 del diseño).
     *
     * @param  Collection<int, Payment>  $payments
     */
    private function ensureDateAfterPayments(Carbon $creditedOn, Collection $payments): void
    {
        $latest = $payments->max(fn (Payment $payment) => $payment->payment_date);

        if ($latest !== null && $creditedOn->lt($latest)) {
            throw new PaymentSettlementException(
                "La acreditación no puede ser anterior al cobro más reciente de la liquidación ({$latest->format('d/m/Y')}).",
                422,
                'SETTLEMENT_DATE_BEFORE_PAYMENT'
            );
        }
    }

    /**
     * El número de la factura-liquidación no se repite en la misma procesadora mientras la liquidación esté vigente
     * (regla 9). Lectura sin bloqueo (un bloqueo de hueco trabaría dos altas al insertar): lo que no vea lo frena la
     * columna única `open_document_number` al crear la cabecera.
     */
    private function ensureNumberIsFree(CardProcessor $processor, string $documentNumber): void
    {
        $exists = CardSettlement::where('card_processor_id', $processor->id)
            ->where('open_document_number', $documentNumber)
            ->exists();

        if ($exists) {
            throw $this->duplicated($processor, $documentNumber);
        }
    }

    private function duplicated(CardProcessor $processor, string $documentNumber): PaymentSettlementException
    {
        return new PaymentSettlementException(
            "La liquidación {$documentNumber} de {$processor->name} ya está registrada: para corregirla, el administrador la anula y se carga de nuevo.",
            409,
            'CARD_SETTLEMENT_DUPLICATED'
        );
    }

    /**
     * Una procesadora inactiva no se elige en liquidaciones nuevas (regla 8).
     */
    private function activeProcessor(int $id): CardProcessor
    {
        $processor = CardProcessor::whereKey($id)->sharedLock()->firstOrFail();

        if (! $processor->is_active) {
            throw new PaymentSettlementException(
                "La procesadora {$processor->name} está inactiva: no se puede elegir.",
                422,
                'CARD_PROCESSOR_INACTIVE'
            );
        }

        return $processor;
    }

    /**
     * Bloquea las facturas y los cobros de la liquidación (por id), después la liquidación y sus líneas.
     */
    private function lockWithPayments(CardSettlement $settlement): CardSettlement
    {
        // Las líneas de una liquidación no cambian: se leen sin bloqueo y después se bloquean por su clave, sin
        // bloquear huecos del índice.
        $lines = PaymentSettlement::where('card_settlement_id', $settlement->id)->get(['id', 'payment_id']);
        $invoiceIds = Payment::whereKey($lines->pluck('payment_id'))->pluck('invoice_id')->unique()->sort()->values();

        Invoice::whereKey($invoiceIds)->orderBy('id')->lockForUpdate()->get();
        Payment::whereKey($lines->pluck('payment_id'))->orderBy('id')->lockForUpdate()->get();
        $settlement = CardSettlement::whereKey($settlement->id)->lockForUpdate()->firstOrFail();
        PaymentSettlement::whereKey($lines->pluck('id'))->orderBy('id')->lockForUpdate()->get();

        return $settlement;
    }
}
