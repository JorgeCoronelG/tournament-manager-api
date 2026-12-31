<?php

namespace App\Models;

use App\Core\Enum\SanctionDuration;
use App\Core\Enum\SanctionOrigin;
use App\Core\Enum\SanctionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Suspensión de un jugador en un torneo. Las de un mismo jugador se cumplen una tras otra, en el orden en que se dieron.
 */
class Sanction extends Model
{
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'player_id' => 'integer',
        'tournament_id' => 'integer',
        'registration_id' => 'integer',
        'match_id' => 'integer',
        'origin' => SanctionOrigin::class,
        'duration_type' => SanctionDuration::class,
        'suspension_matches' => 'integer',
        'suspension_months' => 'integer',
        'starts_on' => 'immutable_date',
        'ends_on' => 'immutable_date',
        'status' => SanctionStatus::class,
        'created_by_user_id' => 'integer',
        'lifted_by_user_id' => 'integer',
        'closed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Player, $this>
     */
    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class)->withTrashed();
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
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class)->withTrashed();
    }

    /**
     * Partido donde se originó.
     *
     * @return BelongsTo<GameMatch, $this>
     */
    public function match(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class, 'match_id')->withTrashed();
    }

    /**
     * Partidos que contaron como cumplidos.
     *
     * @return BelongsToMany<GameMatch, $this>
     */
    public function servedMatches(): BelongsToMany
    {
        return $this->belongsToMany(GameMatch::class, 'sanction_matches', 'sanction_id', 'match_id')->withTimestamps();
    }

    /**
     * Activa, pero todavía no le toca: antes debe cumplir otra.
     */
    public function isWaiting(): bool
    {
        return $this->status === SanctionStatus::ACTIVE && $this->starts_on === null;
    }
}
