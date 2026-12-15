<?php

namespace App\Support;

/**
 * Lo que la emisión fiscal le asigna a una factura (FAC-05): su número, las columnas fiscales que la factura guarda y el
 * mensaje para el usuario si ese número ya lo usó otra factura.
 */
final readonly class FiscalAssignment
{
    /**
     * @param  array<string, mixed>  $attributes  Columnas de `invoices` que se guardan al emitir.
     */
    public function __construct(
        public string $number,
        public array $attributes,
        public string $numberConflictMessage,
    ) {}
}
