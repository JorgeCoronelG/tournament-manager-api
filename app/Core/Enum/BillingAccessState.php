<?php

namespace App\Core\Enum;

/**
 * Situación de pago de un torneo; se calcula, no se guarda.
 */
enum BillingAccessState: string
{
    case OK = 'ok';
    case GRACE = 'grace';
    case SUSPENDED = 'suspended';
}
