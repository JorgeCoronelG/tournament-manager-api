<?php

namespace App\Models;

use App\Core\Enum\DiscountDuration;
use App\Core\Enum\Sport;
use App\Core\Enum\TournamentGender;
use App\Core\Enum\TournamentStatus;
use App\Core\Traits\AdvancedFilter;
use App\Core\Traits\Sortable;
use Carbon\CarbonImmutable;
use Database\Factories\TournamentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Tournament extends Model
{
    /** @use HasFactory<TournamentFactory> */
    use AdvancedFilter, HasFactory, SoftDeletes, Sortable;

    /** En esta versión solo hay jugadores +18. */
    public const MIN_PLAYER_AGE = 18;

    public const MAX_PLAYER_AGE = 99;

    public const DEFAULT_ROUNDS = 1;

    public const DEFAULT_WALKOVER_GOALS = 3;

    public const MIN_WALKOVER_GOALS = 1;

    public const MAX_WALKOVER_GOALS = 99;

    public const DEFAULT_MATCH_DURATION_MINUTES = 60;

    public const MIN_MATCH_DURATION_MINUTES = 20;

    public const MAX_MATCH_DURATION_MINUTES = 180;

    /**
     * @var list<string>
     */
    public array $allowedFilters = ['name', 'gender', 'status', 'start_date'];

    /**
     * @var list<string>
     */
    public array $allowedSorts = ['name', 'start_date', 'created_at'];

    /**
     * league_id y status no se asignan en masa: el primero sale de la ruta y el segundo
     * solo cambia por la transición de estado.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'sport',
        'gender',
        'min_age',
        'max_age',
        'max_roster_size',
        'min_matches_for_playoffs',
        'start_date',
        'rounds',
        'match_duration_minutes',
        'tiebreakers',
        'walkover_goals',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'sport' => Sport::class,
        'gender' => TournamentGender::class,
        'status' => TournamentStatus::class,
        'start_date' => 'date',
        'schedule_start_date' => 'date',
        'tiebreakers' => 'array',
        'walkover_goals' => 'integer',
        'league_plan_id' => 'integer',
        'plan_id' => 'integer',
        'max_teams' => 'integer',
        'monthly_price' => 'float',
        'discount_id' => 'integer',
        'discount_percentage' => 'float',
        'discount_duration_type' => DiscountDuration::class,
        'discount_duration_months' => 'integer',
    ];

    /**
     * @return BelongsTo<League, $this>
     */
    public function league(): BelongsTo
    {
        return $this->belongsTo(League::class);
    }

    /**
     * Plan de la liga con el que se activó; null en planeación y en torneos anteriores a los planes.
     *
     * @return BelongsTo<LeaguePlan, $this>
     */
    public function leaguePlan(): BelongsTo
    {
        return $this->belongsTo(LeaguePlan::class);
    }

    /**
     * @return HasMany<TournamentGroup, $this>
     */
    public function groups(): HasMany
    {
        return $this->hasMany(TournamentGroup::class);
    }

    /**
     * Fuentes de todas las liguillas del torneo.
     *
     * @return HasManyThrough<PlayoffSource, TournamentGroup, $this>
     */
    public function playoffSources(): HasManyThrough
    {
        return $this->hasManyThrough(PlayoffSource::class, TournamentGroup::class, 'tournament_id', 'playoff_group_id');
    }

    /**
     * @return HasMany<GameMatch, $this>
     */
    public function matches(): HasMany
    {
        return $this->hasMany(GameMatch::class);
    }

    /**
     * @return HasMany<TournamentScheduleWindow, $this>
     */
    public function scheduleWindows(): HasMany
    {
        return $this->hasMany(TournamentScheduleWindow::class);
    }

    /**
     * @return HasMany<TournamentScheduleBlock, $this>
     */
    public function scheduleBlocks(): HasMany
    {
        return $this->hasMany(TournamentScheduleBlock::class);
    }

    /**
     * @return HasMany<Registration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    /**
     * Fecha desde la que corre el calendario: la guardada, con la de inicio del torneo como valor por defecto y mínimo.
     */
    public function effectiveScheduleStartDate(): CarbonImmutable
    {
        return $this->clampScheduleStartDate($this->schedule_start_date?->toDateString());
    }

    /**
     * La fecha de calendario recibida o, si es null o anterior al inicio del torneo, la de inicio del torneo.
     */
    public function clampScheduleStartDate(?string $date): CarbonImmutable
    {
        $minimum = $this->start_date->toDateString();

        return CarbonImmutable::parse($date === null || $date < $minimum ? $minimum : $date);
    }

    /**
     * Si el torneo ya entró a la liguilla (tiene llaves eliminatorias). Desde entonces las plantillas se cierran.
     */
    public function playoffsStarted(): bool
    {
        return DB::table('playoff_ties')
            ->join('tournament_groups', 'tournament_groups.id', '=', 'playoff_ties.group_id')
            ->where('tournament_groups.tournament_id', $this->id)
            ->exists()
            || DB::table('brackets')
                ->join('tournament_groups', 'tournament_groups.id', '=', 'brackets.group_id')
                ->where('tournament_groups.tournament_id', $this->id)
                ->exists();
    }
}
