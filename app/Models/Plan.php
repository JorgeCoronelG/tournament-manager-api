<?php

namespace App\Models;

use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory;

    public const MIN_TEAMS = 2;

    public const MAX_TEAMS = 65535;

    public const MAX_MONTHLY_PRICE = 99999999.99;

    public const NAME_MAX_LENGTH = 100;

    /**
     * is_active no se asigna en masa: solo cambia con su propio PATCH.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'max_teams', 'monthly_price'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['is_active' => true];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'max_teams' => 'integer',
        'monthly_price' => 'float',
        'is_active' => 'boolean',
    ];

    /**
     * Un plan está en uso cuando alguna liga no eliminada lo tiene asignado o algún torneo se activó con él; entonces
     * su tope y su precio quedan fijos, aunque después se quite de todas las ligas.
     */
    public function isInUse(): bool
    {
        return $this->leaguesCount() > 0 || $this->tournamentsCount() > 0;
    }

    /**
     * Ligas distintas que lo tienen asignado hoy. Los listados lo precargan con el scope withLeaguesCount.
     */
    public function leaguesCount(): int
    {
        $preloaded = $this->getAttributes()['leagues_count'] ?? null;

        return is_numeric($preloaded) ? (int) $preloaded : $this->leaguePlansInUse()->distinct()->count('league_id');
    }

    /**
     * Torneos activados con este plan. Los listados lo precargan con withCount('tournaments').
     */
    public function tournamentsCount(): int
    {
        $preloaded = $this->getAttributes()['tournaments_count'] ?? null;

        return is_numeric($preloaded) ? (int) $preloaded : $this->tournaments()->count();
    }

    /**
     * Agrega `leagues_count` en la misma consulta; withCount no cuenta valores distintos.
     *
     * @param  Builder<Plan>  $query
     */
    public function scopeWithLeaguesCount(Builder $query): void
    {
        $query->addSelect(['leagues_count' => LeaguePlan::query()
            ->selectRaw('count(distinct league_id)')
            ->whereColumn('plan_id', 'plans.id')
            ->whereHas('league')]);
    }

    /**
     * @return HasMany<Tournament, $this>
     */
    public function tournaments(): HasMany
    {
        return $this->hasMany(Tournament::class, 'plan_id');
    }

    /**
     * @return HasMany<LeaguePlan, $this>
     */
    public function leaguePlans(): HasMany
    {
        return $this->hasMany(LeaguePlan::class, 'plan_id');
    }

    /**
     * Planes de liga vigentes: los de ligas eliminadas se conservan como historial, pero no bloquean.
     *
     * @return HasMany<LeaguePlan, $this>
     */
    public function leaguePlansInUse(): HasMany
    {
        return $this->leaguePlans()->whereHas('league');
    }
}
