<?php

namespace App\Support;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;

/**
 * Copia de los datos del emisor (FAC-01, historial 2.162; N-2, historial 2.160). La factura copia al emitirse los
 * datos del taller que muestra su comprobante; la nota de crédito, que se emite fuera del sistema, copia al
 * registrarse solo RUC y razón social. Los documentos anteriores no tienen copia y no se completan (D-06): su PDF
 * muestra los datos actuales con una leyenda (D-06b, historial 2.159).
 */
final class IssuerSnapshot
{
    /**
     * Claves de la factura que salen de `config('company')`: las que muestra el PDF.
     */
    public const INVOICE_KEYS = ['name', 'legal_name', 'tax_id', 'activity', 'address', 'city', 'phone', 'email'];

    /**
     * Dirección y ciudad del establecimiento emisor cuando está registrado (FAC-08): vacías en la casa matriz, que usa
     * el domicilio principal, y en las copias anteriores a FAC-08 (que no tienen `establishment_city`).
     */
    public const ESTABLISHMENT_KEYS = ['establishment_address', 'establishment_city'];

    public const CREDIT_NOTE_KEYS = ['tax_id', 'legal_name'];

    public const PDF_LEGEND = 'Datos del emisor vigentes al reimprimir: el documento es anterior a la copia de los datos de su emisión.';

    /**
     * @param  array{address: string, city: string|null}|null  $establishment  El de la emisión fiscal; `null` en la casa matriz.
     * @return array<string, string|null>
     */
    public static function forInvoice(?array $establishment = null): array
    {
        return [
            ...self::current(self::INVOICE_KEYS),
            'establishment_address' => $establishment['address'] ?? null,
            'establishment_city' => $establishment['city'] ?? null,
        ];
    }

    /**
     * @return array<string, string|null>
     */
    public static function forCreditNote(): array
    {
        return self::current(self::CREDIT_NOTE_KEYS);
    }

    /**
     * Si el documento debería tener copia y si la tiene: `null` mientras es borrador (todavía no se emitió).
     */
    public static function available(?array $snapshot, bool $issued): ?bool
    {
        return $issued ? $snapshot !== null : null;
    }

    /**
     * Datos del emisor para el PDF de la factura: la copia si la tiene; si no, los actuales, con la leyenda cuando el
     * documento ya se emitió (un borrador no la lleva).
     *
     * @return array{company: array<string, string|null>, legend: string|null}
     */
    public static function forInvoicePdf(Invoice $invoice): array
    {
        $keys = [...self::INVOICE_KEYS, ...self::ESTABLISHMENT_KEYS];

        if ($invoice->issuer_snapshot !== null) {
            return ['company' => [...array_fill_keys($keys, null), ...$invoice->issuer_snapshot], 'legend' => null];
        }

        // Sin copia no se completa la dirección del establecimiento (D-06): solo los datos vigentes del taller.
        return [
            'company' => [...array_fill_keys($keys, null), ...self::current(self::INVOICE_KEYS)],
            'legend' => $invoice->status === InvoiceStatus::DRAFT ? null : self::PDF_LEGEND,
        ];
    }

    /**
     * Valores vigentes de la configuración del taller: la base y, lo no guardado, el .env (reglas 6.32). Los vacíos
     * se guardan como `null`.
     *
     * @param  list<string>  $keys
     * @return array<string, string|null>
     */
    private static function current(array $keys): array
    {
        return collect($keys)
            ->mapWithKeys(fn (string $key) => [$key => filled(config("company.{$key}")) ? (string) config("company.{$key}") : null])
            ->all();
    }
}
