<?php

namespace App\Core\Enum;

enum PaymentMethod: string
{
    case CASH = 'cash';
    case TRANSFER = 'transfer';
    case OTHER = 'other';
}
