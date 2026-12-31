<?php

namespace App\Core\Enum;

enum SanctionStatus: string
{
    /** Vigente (con starts_on) o en espera de que termine la anterior (sin starts_on). */
    case ACTIVE = 'active';
    case COMPLETED = 'completed';
    /** La quitó un administrador o se corrigió la tarjeta que la originó. */
    case LIFTED = 'lifted';
    /** El torneo terminó sin que se cumpliera. */
    case EXPIRED = 'expired';
}
