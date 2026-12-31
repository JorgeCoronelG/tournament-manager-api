<?php

namespace App\Core\Enum;

enum SanctionOrigin: string
{
    case RED_CARD = 'red_card';
    case YELLOW_CARDS = 'yellow_cards';
    case LEAGUE = 'league';
}
