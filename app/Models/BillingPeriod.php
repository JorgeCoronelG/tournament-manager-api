<?php

namespace App\Models;

use App\Core\Enum\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Periodo mensual ya iniciado de un torneo. Se crea una vez y su importe no se vuelve a calcular.
 */
class BillingPeriod extends Model
{
    /**
     * Solo lo escribe la sincronización.
     *
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'tournament_id' => 'integer',
        'league_id' => 'integer',
        'number' => 'integer',
        'starts_on' => 'immutable_date',
        'ends_on' => 'immutable_date',
        'list_price' => 'float',
        'discount_percentage' => 'float',
        'discount_amount' => 'float',
        'amount' => 'float',
        'payment_status' => PaymentStatus::class,
        'paid_at' => 'datetime',
        'paid_by' => 'integer',
    ];

    /**
     * @return BelongsTo<Tournament, $this>
     */
    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }
}
