<?php

namespace App\Core\Enum;

/**
 * Momento de un partido en curso según el reloj del árbitro. A diferencia de MatchPeriod (el tiempo en que pasó un
 * evento), incluye los descansos.
 */
enum MatchLivePeriod: string
{
    case FIRST_HALF = 'first_half';
    case HALFTIME = 'halftime';
    case SECOND_HALF = 'second_half';
    case BEFORE_EXTRA = 'before_extra';
    case EXTRA_FIRST = 'extra_first';
    case EXTRA_BREAK = 'extra_break';
    case EXTRA_SECOND = 'extra_second';
}
