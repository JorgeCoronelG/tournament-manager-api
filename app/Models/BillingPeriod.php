<?php

namespace App\Models;

use App\Core\Enum\PaymentMethod;
use App\Core\Enum\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Periodo mensual ya iniciado de un torneo. Se crea una vez y su importe no se vuelve a calcular.
 */
class BillingPeriod extends Model
{
    /**
     * Solo lo escriben la sincronización, el ajuste manual y los pagos, con forceFill.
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
        'paid_on' => 'immutable_date',
        'payment_method' => PaymentMethod::class,
        'adjusted_at' => 'datetime',
        'adjusted_by' => 'integer',
        'original_discount_percentage' => 'float',
        'original_discount_amount' => 'float',
        'original_amount' => 'float',
    ];

    /**
     * Quien registró el pago.
     *
     * @return BelongsTo<User, $this>
     */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /**
     * Quien hizo el último ajuste manual.
     *
     * @return BelongsTo<User, $this>
     */
    public function adjuster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjusted_by');
    }

    /**
     * @return BelongsTo<Tournament, $this>
     */
    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }
}
