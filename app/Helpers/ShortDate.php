<?php

namespace App\Helpers;

use Carbon\CarbonInterface;

/**
 * Fecha corta para los mensajes que ve el usuario, igual que en el panel: «7 nov».
 * Sin depender del locale de Carbon.
 */
class ShortDate
{
    private const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public static function format(CarbonInterface $date): string
    {
        return $date->day.' '.self::MONTHS[$date->month - 1];
    }
}
