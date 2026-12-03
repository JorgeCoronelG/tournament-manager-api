<?php

namespace App\Models;

use Database\Factories\LeaguePlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plan asignado a una liga: cuántos torneos activos puede tener con él, con las condiciones copiadas al asignarlo.
 */
class LeaguePlan extends Model
{
    /** @use HasFactory<LeaguePlanFactory> */
    use HasFactory;

    public const MIN_QUANTITY = 1;

    public const MAX_QUANTITY = 65535;

    /**
     * league_id sale de la ruta y created_by del usuario autenticado: no se asignan en masa.
     *
     * @var list<string>
     */
    protected $fillable = ['plan_id', 'quantity', 'plan_name', 'max_teams', 'monthly_price'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'league_id' => 'integer',
        'plan_id' => 'integer',
        'quantity' => 'integer',
        'max_teams' => 'integer',
        'monthly_price' => 'float',
        'created_by' => 'integer',
    ];

    /**
     * Torneos en curso o en liguilla que usan este plan.
     *
     * Fase 3: aún no existen las columnas que ligan el torneo con el plan de la liga. Este es el único método que hay que completar.
     */
    public function occupied(): int
    {
        return 0;
    }

    /**
     * @return BelongsTo<League, $this>
     */
    public function league(): BelongsTo
    {
        return $this->belongsTo(League::class);
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
