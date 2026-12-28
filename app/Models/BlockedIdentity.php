<?php

namespace App\Models;

use App\Core\Enum\BlockedIdentityReason;
use Illuminate\Database\Eloquent\Model;

/**
 * Correo (solo su HMAC) de una cuenta eliminada con un veto o una sanción vigente: no puede volver a registrarse.
 */
class BlockedIdentity extends Model
{
    const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = ['email_hash', 'league_id', 'reason'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'league_id' => 'integer',
        'reason' => BlockedIdentityReason::class,
    ];
}
