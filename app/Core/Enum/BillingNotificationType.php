<?php

namespace App\Core\Enum;

/**
 * Avisos por correo al administrador de liga sobre los cobros de sus torneos.
 */
enum BillingNotificationType: string
{
    case UPCOMING = 'upcoming';
    case GRACE_STARTED = 'grace_started';
    case BLOCKED = 'blocked';
}
