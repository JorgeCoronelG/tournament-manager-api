<?php

namespace App\Core\Enum;

enum SanctionDuration: string
{
    case MATCHES = 'matches';
    case MONTHS = 'months';
    case TOURNAMENT = 'tournament';
}
