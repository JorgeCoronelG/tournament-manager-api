<?php

namespace App\Core\Enum;

/**
 * Columnas por las que se puede ordenar la facturación del mes.
 */
enum BillingSort: string
{
    case LEAGUE = 'league';
    case TOURNAMENT = 'tournament';
    case PERIOD = 'period';
    case AMOUNT = 'amount';
    case STATUS = 'status';
}
