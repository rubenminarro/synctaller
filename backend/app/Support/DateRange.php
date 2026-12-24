<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Período sobre una columna DATE, con los dos días incluidos. A diferencia de whereDate(), que envuelve la columna en
 * date(), deja usar su índice (R-5). El límite superior es «menor que el día siguiente» porque SQLite guarda la fecha con hora.
 */
class DateRange
{
    public static function apply(Builder $query, string $column, CarbonInterface $from, CarbonInterface $to): void
    {
        $query
            ->where($column, '>=', $from->toDateString())
            ->where($column, '<', $to->copy()->addDay()->toDateString());
    }
}
