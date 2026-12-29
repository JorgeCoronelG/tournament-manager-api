<?php

namespace App\Models;

use App\Core\Enum\BillingNotificationType;
use Illuminate\Database\Eloquent\Model;

/**
 * Control de los avisos de cobro: uno por torneo, número de periodo y tipo. Solo lo escribe su repositorio.
 */
class BillingNotification extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'tournament_id' => 'integer',
        'league_id' => 'integer',
        'period_number' => 'integer',
        'type' => BillingNotificationType::class,
        'sent_at' => 'datetime',
    ];
}
