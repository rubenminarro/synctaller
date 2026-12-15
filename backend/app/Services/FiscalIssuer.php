<?php

namespace App\Services;

use App\Exceptions\InvoiceException;
use App\Models\Invoice;
use App\Support\FiscalAssignment;
use Carbon\CarbonInterface;

/**
 * Emisión fiscal de una factura (FAC-05): numera y deja los datos fiscales. La facturación comercial
 * (`InvoiceService`) valida la factura y delega aquí. Hoy la implementa `StampIssuer` (timbrado); una emisión
 * electrónica sería otra implementación.
 *
 * Se llama dentro de la transacción de la emisión y con la factura ya bloqueada: lo que bloquee la implementación va
 * después de la factura.
 */
interface FiscalIssuer
{
    /**
     * @param  int|null  $stampId  El timbrado que eligió el usuario (`invoice_stamp_id`), si hay más de uno vigente.
     *
     * @throws InvoiceException
     */
    public function assign(Invoice $invoice, ?int $stampId, CarbonInterface $date): FiscalAssignment;
}
