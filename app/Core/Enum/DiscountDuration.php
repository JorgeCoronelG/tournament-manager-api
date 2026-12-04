<?php

namespace App\Core\Enum;

/**
 * Cuánto dura un descuento: un número de meses o todo el torneo.
 */
enum DiscountDuration: string
{
    case MONTHS = 'months';
    case WHOLE_TOURNAMENT = 'whole_tournament';
}
