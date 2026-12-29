<?php

namespace App\Helpers;

use Carbon\CarbonInterface;

/**
 * Fecha con el mes completo para los correos: «7 de noviembre». En el panel se usa ShortDate.
 * Sin depender del locale de Carbon.
 */
class LongDate
{
    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    public static function format(CarbonInterface $date): string
    {
        return $date->day.' de '.self::MONTHS[$date->month - 1];
    }
}
