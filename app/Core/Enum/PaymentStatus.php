<?php

namespace App\Core\Enum;

enum PaymentStatus: string
{
    case PENDING = 'pending';
    case PAID = 'paid';
    case NO_CHARGE = 'no_charge';
}
