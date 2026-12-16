<?php

namespace App\Services;

use App\Exceptions\InvoiceException;
use App\Models\Establishment;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use App\Support\FiscalAssignment;
use Carbon\CarbonInterface;

/**
 * Emisión con timbrado (FAC-05, regla 6.10): toma el timbrado activo y vigente con `lockForUpdate`, le asigna su
 * próximo número y lo avanza. Si la emisión se revierte, el timbrado tampoco avanza.
 */
class StampIssuer implements FiscalIssuer
{
    public function assign(Invoice $invoice, ?int $stampId, CarbonInterface $date): FiscalAssignment
    {
        $stamp = $this->lockStamp($stampId, $date);

        // FAC-02: hasta el número final autorizado, si lo tiene; si no, hasta el tope de la numeración.
        if ($stamp->isExhausted()) {
            throw new InvoiceException(
                "El timbrado {$stamp->stamp_number} agotó su numeración.",
                422,
                'INVOICE_STAMP_EXHAUSTED'
            );
        }

        $number = $stamp->formatNumber($stamp->next_number);

        $stamp->update(['next_number' => $stamp->next_number + 1]);

        return new FiscalAssignment(
            number: $number,
            attributes: [
                'invoice_stamp_id' => $stamp->id,
                'stamp_number' => $stamp->stamp_number,
                'stamp_valid_from' => $stamp->valid_from,
                'stamp_valid_until' => $stamp->valid_until,
            ],
            numberConflictMessage: "El número {$number} ya fue usado por otra factura. Desactive el timbrado {$stamp->stamp_number} y registre otro con un próximo número mayor.",
            // FAC-08: la dirección propia del establecimiento, si está registrado; sin registro es la casa matriz.
            establishment: Establishment::firstWhere('code', $stamp->establishment)?->forIssuerSnapshot(),
        );
    }

    /**
     * El timbrado indicado, o el único activo y vigente a la fecha.
     */
    private function lockStamp(?int $stampId, CarbonInterface $date): InvoiceStamp
    {
        $query = InvoiceStamp::active()->validOn($date)->lockForUpdate();

        $stamps = $stampId ? $query->whereKey($stampId)->get() : $query->get();

        if ($stamps->isEmpty()) {
            throw new InvoiceException(
                'No hay un timbrado activo y vigente para emitir la factura.',
                422,
                'INVOICE_STAMP_NOT_AVAILABLE'
            );
        }

        if ($stamps->count() > 1) {
            throw new InvoiceException(
                'Hay más de un timbrado vigente: indique invoice_stamp_id.',
                422,
                'INVOICE_STAMP_REQUIRED'
            );
        }

        return $stamps->first();
    }
}
