<?php

namespace App\Core\Enum;

enum BlockedIdentityReason: string
{
    case BAN = 'ban';
    case SANCTION = 'sanction';
}
