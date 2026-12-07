<?php

namespace App\Support;

/**
 * Dígito verificador del RUC paraguayo (V10, reglas 6.1): módulo 11 de la SET,
 * con pesos de 2 a 11 de derecha a izquierda. Un documento tiene forma de RUC
 * cuando son dígitos, un guion y un dígito (80012345-0); la CI sin guion no lo es.
 */
final class Ruc
{
    private const PATTERN = '/^(\d+)-(\d)$/';

    private const MAX_WEIGHT = 11;

    /**
     * True si el documento no tiene forma de RUC o si su dígito verificador es el correcto.
     */
    public static function isValid(string $document): bool
    {
        if (preg_match(self::PATTERN, $document, $parts) !== 1) {
            return true;
        }

        return self::checkDigit($parts[1]) === (int) $parts[2];
    }

    public static function checkDigit(string $base): int
    {
        $sum = 0;
        $weight = 2;

        foreach (array_reverse(str_split($base)) as $digit) {
            $sum += (int) $digit * $weight;
            $weight = $weight >= self::MAX_WEIGHT ? 2 : $weight + 1;
        }

        $remainder = $sum % 11;

        return $remainder > 1 ? 11 - $remainder : 0;
    }

    /**
     * El RUC completo de una base: "80012345" → "80012345-0".
     */
    public static function withCheckDigit(string $base): string
    {
        return $base.'-'.self::checkDigit($base);
    }
}
