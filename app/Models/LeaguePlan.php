<?php

namespace App\Models;

use App\Core\Enum\DiscountDuration;
use App\Core\Enum\TournamentStatus;
use Database\Factories\LeaguePlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
     * @var array<string, mixed>
     */
    protected $attributes = ['discount_uses' => 0];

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
        'discount_id' => 'integer',
        'discount_percentage' => 'float',
        'discount_duration_type' => DiscountDuration::class,
        'discount_duration_months' => 'integer',
        'discount_uses' => 'integer',
    ];

    /**
     * El descuento se consume una sola vez por lugar del plan.
     */
    public function hasDiscountAvailable(): bool
    {
        return $this->discount_name !== null && $this->discount_uses < $this->quantity;
    }

    /**
     * Torneos en curso o en liguilla activados con este plan. Los listados lo precargan con
     * withCount('occupyingTournaments').
     */
    public function occupied(): int
    {
        $preloaded = $this->getAttributes()['occupying_tournaments_count'] ?? null;

        return is_numeric($preloaded) ? (int) $preloaded : $this->occupyingTournaments()->count();
    }

    /**
     * @return HasMany<Tournament, $this>
     */
    public function occupyingTournaments(): HasMany
    {
        return $this->hasMany(Tournament::class)->whereIn('status', [TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS]);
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
