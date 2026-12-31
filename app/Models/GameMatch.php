<?php

namespace App\Models;

use App\Core\Enum\MatchEventType;
use App\Core\Enum\MatchLivePeriod;
use App\Core\Enum\MatchPhase;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\WalkoverCause;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Partido (tabla `matches`; `Match` es palabra reservada en PHP). Los de fase regular llevan group_id, matchday y round_number.
 */
class GameMatch extends Model
{
    use SoftDeletes;

    /** Un partido que el árbitro inició y nunca cerró deja de salir en vivo después de estas horas. */
    private const LIVE_MAX_HOURS = 6;

    protected $table = 'matches';

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'phase' => MatchPhase::class,
        'status' => MatchStatus::class,
        'started_at' => 'datetime',
        'live_period' => MatchLivePeriod::class,
        'match_datetime' => 'datetime',
        'scheduled_date' => 'date',
        'original_match_datetime' => 'datetime',
        'schedule_locked' => 'boolean',
        'generates_sanctions' => 'boolean',
        'is_walkover' => 'boolean',
        'walkover_cause' => WalkoverCause::class,
        'walkover_loser_registration_id' => 'integer',
        'leg' => 'integer',
        'round_index' => 'integer',
        'bracket_position' => 'integer',
        'field_id' => 'integer',
        'referee_user_id' => 'integer',
        'home_registration_id' => 'integer',
        'away_registration_id' => 'integer',
    ];

    /**
     * @return BelongsTo<TournamentGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(TournamentGroup::class, 'group_id');
    }

    /**
     * @return BelongsTo<PlayoffTie, $this>
     */
    public function tie(): BelongsTo
    {
        return $this->belongsTo(PlayoffTie::class, 'tie_id');
    }

    /**
     * @return BelongsTo<Field, $this>
     */
    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function referee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referee_user_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Tournament, $this>
     */
    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    /**
     * @return BelongsTo<Registration, $this>
     */
    public function home(): BelongsTo
    {
        return $this->belongsTo(Registration::class, 'home_registration_id');
    }

    /**
     * @return BelongsTo<Registration, $this>
     */
    public function away(): BelongsTo
    {
        return $this->belongsTo(Registration::class, 'away_registration_id');
    }

    /**
     * Goles y autogoles sin anular, para el marcador del partido en vivo.
     *
     * @return HasMany<MatchEvent, $this>
     */
    public function liveGoals(): HasMany
    {
        return $this->hasMany(MatchEvent::class, 'match_id')
            ->where('is_voided', false)
            ->whereIn('type', [MatchEventType::GOAL, MatchEventType::OWN_GOAL]);
    }

    /**
     * El árbitro ya lo inició y todavía no tiene marcador final.
     */
    public function isLive(): bool
    {
        return $this->status === MatchStatus::SCHEDULED
            && $this->started_at !== null
            && $this->started_at->greaterThan(now()->subHours(self::LIVE_MAX_HOURS));
    }

    /**
     * Marcador según los eventos recibidos; un autogol suma al rival.
     *
     * @return array{home: int, away: int}
     */
    public function liveScore(): array
    {
        $home = $this->liveGoals
            ->filter(fn (MatchEvent $goal) => ($goal->registration_id === $this->home_registration_id) === ($goal->type === MatchEventType::GOAL))
            ->count();

        return ['home' => $home, 'away' => $this->liveGoals->count() - $home];
    }

    /**
     * Global de un cruce de ida y vuelta, en la vuelta y con los dos partidos jugados.
     *
     * @return array{home: int, away: int}|null
     */
    public function aggregateScore(): ?array
    {
        if ($this->leg !== 2 || $this->tie === null || $this->home_score === null || $this->away_score === null) {
            return null;
        }

        $home = 0;
        $away = 0;

        foreach ($this->tie->matches as $leg) {
            if ($leg->home_score === null || $leg->away_score === null) {
                return null;
            }

            foreach ([[$leg->home_registration_id, (int) $leg->home_score], [$leg->away_registration_id, (int) $leg->away_score]] as [$registrationId, $goals]) {
                if ($registrationId === $this->home_registration_id) {
                    $home += $goals;
                } elseif ($registrationId === $this->away_registration_id) {
                    $away += $goals;
                }
            }
        }

        return ['home' => $home, 'away' => $away];
    }

    /**
     * Ganador del cruce de liguilla, solo en el partido que lo decide (partido único o vuelta).
     */
    public function tieWinnerId(): ?int
    {
        if ($this->tie === null || $this->leg === 1) {
            return null;
        }

        return $this->tie->winner_registration_id;
    }
}
