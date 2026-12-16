<?php

namespace App\Support;

/**
 * Lo que la emisión fiscal le asigna a una factura (FAC-05): su número, las columnas fiscales que la factura guarda, el
 * mensaje para el usuario si ese número ya lo usó otra factura y, si el establecimiento emisor tiene dirección propia,
 * esa dirección para la copia del emisor (FAC-08).
 */
final readonly class FiscalAssignment
{
    /**
     * @param  array<string, mixed>  $attributes  Columnas de `invoices` que se guardan al emitir.
     * @param  array{address: string, city: string|null}|null  $establishment  `null` en la casa matriz.
     */
    public function __construct(
        public string $number,
        public array $attributes,
        public string $numberConflictMessage,
        public ?array $establishment = null,
    ) {}
}
