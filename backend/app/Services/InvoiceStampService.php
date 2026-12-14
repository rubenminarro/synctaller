<?php

namespace App\Services;

use App\Exceptions\InvoiceException;
use App\Models\Invoice;
use App\Models\InvoiceStamp;
use Illuminate\Support\Facades\DB;

/**
 * Timbrados: solo uno activo por establecimiento y punto de expedición. Al crearlo
 * activo o reactivarlo, su próximo número tiene que ser mayor al último usado en ese
 * establecimiento y punto (INT-02, mitigación hasta N-1): `invoices.number` es único
 * sin el timbrado, y un número repetido haría fallar la emisión.
 */
class InvoiceStampService
{
    public function create(array $data): InvoiceStamp
    {
        return DB::transaction(function () use ($data) {

            // El formulario manda null si el campo queda vacío: sin esto, el null pisaba el valor por defecto.
            $stamp = new InvoiceStamp([
                ...$data,
                'next_number' => $data['next_number'] ?? 1,
                'is_active' => $data['is_active'] ?? true,
            ]);

            $this->ensureSingleActive($stamp);
            $this->ensureNumberAvailable($stamp);

            $stamp->save();

            return $stamp->refresh();
        });
    }

    public function update(InvoiceStamp $stamp, array $data): InvoiceStamp
    {
        return DB::transaction(function () use ($stamp, $data) {

            $stamp = InvoiceStamp::whereKey($stamp->id)->lockForUpdate()->firstOrFail();

            $stamp->fill($data);

            if ($stamp->valid_until->lt($stamp->valid_from)) {
                throw new InvoiceException(
                    'La fecha de vencimiento del timbrado no puede ser anterior al inicio de vigencia.',
                    422,
                    'INVOICE_STAMP_INVALID_PERIOD'
                );
            }

            $this->ensureSingleActive($stamp);

            // Solo al reactivarlo: un timbrado activo ya avanzó sobre sus propios números.
            if ($stamp->isDirty('is_active')) {
                $this->ensureNumberAvailable($stamp);
            }

            $stamp->save();

            return $stamp->refresh();
        });
    }

    /**
     * El próximo número de un timbrado activo debe ser mayor al último usado en su
     * establecimiento y punto, por cualquier timbrado (las facturas anuladas cuentan:
     * su número no se reutiliza).
     */
    private function ensureNumberAvailable(InvoiceStamp $stamp): void
    {
        if (! $stamp->is_active) {
            return;
        }

        $prefix = "{$stamp->establishment}-{$stamp->expedition_point}-";
        $last = Invoice::query()->where('number', 'like', $prefix.'%')->max('number');

        if ($last === null) {
            return;
        }

        $lastSequence = (int) substr($last, strlen($prefix));

        if ($stamp->next_number <= $lastSequence) {
            throw new InvoiceException(
                "El próximo número del timbrado ({$stamp->formatNumber($stamp->next_number)}) ya se usó: el último número emitido en "
                ."{$stamp->establishment}-{$stamp->expedition_point} es {$last}. El próximo número debe ser mayor a {$lastSequence}.",
                409,
                'INVOICE_STAMP_NUMBER_CONFLICT'
            );
        }
    }

    private function ensureSingleActive(InvoiceStamp $stamp): void
    {
        if (! $stamp->is_active) {
            return;
        }

        $other = InvoiceStamp::active()
            ->where('establishment', $stamp->establishment)
            ->where('expedition_point', $stamp->expedition_point)
            ->when($stamp->exists, fn ($query) => $query->whereKeyNot($stamp->id))
            ->exists();

        if ($other) {
            throw new InvoiceException(
                "Ya hay un timbrado activo para {$stamp->establishment}-{$stamp->expedition_point}. Desactívelo primero.",
                409,
                'INVOICE_STAMP_OVERLAP'
            );
        }
    }
}
