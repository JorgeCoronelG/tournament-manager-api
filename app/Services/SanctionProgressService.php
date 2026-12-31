<?php

namespace App\Services;

use App\Contracts\Services\SanctionProgressServiceInterface;
use App\Core\Enum\MatchEventType;
use App\Core\Enum\MatchPhase;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\SanctionDuration;
use App\Core\Enum\SanctionOrigin;
use App\Core\Enum\SanctionStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use App\Models\Player;
use App\Models\Roster;
use App\Models\Sanction;
use App\Models\Tournament;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type Served array{match: GameMatch, owner: int|null, at: CarbonImmutable}
 */
class SanctionProgressService implements SanctionProgressServiceInterface
{
    public const REASON_RED = 'Roja directa';

    public const REASON_DOUBLE_YELLOW = 'Doble amarilla';

    public const REASON_CARD_CORRECTED = 'Se corrigió la tarjeta';

    public function settle(int $playerId, int $tournamentId, ?GameMatch $played = null): void
    {
        DB::transaction(function () use ($playerId, $tournamentId, $played): void {
            $this->lockPlayer($playerId);

            $sanctions = Sanction::query()
                ->where('player_id', $playerId)
                ->where('tournament_id', $tournamentId)
                ->whereIn('status', [SanctionStatus::ACTIVE, SanctionStatus::COMPLETED])
                ->with(['match', 'servedMatches'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $pool = $this->servedPool($sanctions, $playerId, $tournamentId, $played);
            $previousEnd = null;
            $waiting = false;

            foreach ($sanctions as $sanction) {
                if ($waiting) {
                    $sanction->forceFill(['status' => SanctionStatus::ACTIVE, 'starts_on' => null, 'ends_on' => null, 'closed_at' => null])->save();

                    continue;
                }

                $previousEnd = $this->advance($sanction, $previousEnd, $pool);
                $waiting = $previousEnd === null;
            }

            // Lo que ya no le corresponde a ninguna deja de contar.
            foreach ($pool as $item) {
                if ($item['owner'] !== null) {
                    DB::table('sanction_matches')->where('sanction_id', $item['owner'])->where('match_id', $item['match']->id)->delete();
                }
            }
        });
    }

    /**
     * Partidos que el jugador ya cumplió en sus sanciones por partidos (y el recién jugado), por fecha. Se reparten de
     * nuevo en orden: si se anula uno, el siguiente ocupa su lugar.
     *
     * @param  Collection<int, Sanction>  $sanctions
     * @return array<int, Served>
     */
    private function servedPool(Collection $sanctions, int $playerId, int $tournamentId, ?GameMatch $played): array
    {
        $pool = [];

        foreach ($sanctions as $sanction) {
            if ($sanction->duration_type !== SanctionDuration::MATCHES) {
                continue;
            }

            foreach ($sanction->servedMatches as $match) {
                $pivot = $match->getRelationValue('pivot');
                $recorded = $pivot instanceof Pivot ? $pivot->getAttribute('created_at') : null;
                $pool[] = ['match' => $match, 'owner' => $sanction->id, 'at' => $this->playedAt($match, $recorded instanceof CarbonInterface ? $recorded : null)];
            }
        }

        if ($played !== null && ! $this->alreadyCounted($played, $playerId, $tournamentId)) {
            $pool[] = ['match' => $played, 'owner' => null, 'at' => $this->playedAt($played, null)];
        }

        usort($pool, fn (array $a, array $b) => [$a['at']->getTimestamp(), $a['match']->id] <=> [$b['at']->getTimestamp(), $b['match']->id]);

        return $pool;
    }

    private function alreadyCounted(GameMatch $match, int $playerId, int $tournamentId): bool
    {
        return Sanction::query()
            ->where('player_id', $playerId)
            ->where('tournament_id', $tournamentId)
            ->whereHas('servedMatches', fn (Builder $served) => $served->whereKey($match->id))
            ->exists();
    }

    /**
     * Pone al día la sanción que le toca al jugador.
     *
     * @param  array<int, Served>  $pool  Partidos cumplidos; se quitan los que toma esta sanción
     * @return CarbonImmutable|null Cuándo terminó; null si sigue vigente
     */
    private function advance(Sanction $sanction, ?CarbonImmutable $previousEnd, array &$pool): ?CarbonImmutable
    {
        [$from, $startsOn] = $this->startOf($sanction, $previousEnd);
        $endsOn = null;
        $end = null;

        if ($sanction->duration_type === SanctionDuration::MONTHS) {
            $endsOn = $startsOn->addMonthsNoOverflow((int) $sanction->suspension_months);
            // Ese día todavía está suspendido.
            $end = $endsOn->lessThan(CarbonImmutable::today()) ? $endsOn->endOfDay() : null;
        } elseif ($sanction->duration_type === SanctionDuration::MATCHES) {
            $served = 0;

            foreach ($pool as $key => $item) {
                if ($served >= $sanction->suspension_matches) {
                    break;
                }

                if (! $this->countsFor($sanction, $item, $from)) {
                    continue;
                }

                $this->assign($sanction, $item);
                $served++;
                unset($pool[$key]);
                $end = $item['at'];
            }

            $end = $served >= $sanction->suspension_matches ? $end : null;
        }

        $sanction->forceFill([
            'status' => $end === null ? SanctionStatus::ACTIVE : SanctionStatus::COMPLETED,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'closed_at' => $end === null ? null : ($sanction->closed_at ?? ($endsOn === null ? now() : $end)),
        ])->save();

        return $end;
    }

    /**
     * Desde cuándo cuenta: al terminar la anterior o, si no había otra, desde que se creó. El día guardado solo se
     * respeta si es posterior: lo ponen el cambio a meses y quitar la anterior.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} El momento para comparar partidos y el día de inicio
     */
    private function startOf(Sanction $sanction, ?CarbonImmutable $previousEnd): array
    {
        $created = CarbonImmutable::instance($sanction->created_at ?? now());
        $from = $created;

        // Una automática cuenta desde el partido de la tarjeta, aunque su resultado se haya capturado días después.
        if ($sanction->origin !== SanctionOrigin::LEAGUE && $sanction->match !== null) {
            $from = $from->min($this->playedAt($sanction->match, $created));
        }

        $startsOn = $created->startOfDay();

        if ($previousEnd !== null) {
            $from = $from->max($previousEnd);
            $startsOn = $startsOn->max($previousEnd->startOfDay());
        }

        if ($sanction->starts_on !== null && $sanction->starts_on->greaterThan($startsOn)) {
            $startsOn = $sanction->starts_on;
            $from = $from->max($startsOn);
        }

        return [$from, $startsOn];
    }

    /**
     * No cuentan el partido donde se originó ni los que se jugaron antes de que empezara. Sin fecha, sí cuenta.
     *
     * @param  Served  $item
     */
    private function countsFor(Sanction $sanction, array $item, CarbonImmutable $from): bool
    {
        $match = $item['match'];

        if ($item['owner'] === $sanction->id) {
            return true;
        }

        if ($match->id === $sanction->match_id) {
            return false;
        }

        if ($match->match_datetime !== null) {
            return $match->match_datetime->greaterThanOrEqualTo($from);
        }

        return $match->scheduled_date === null || $match->scheduled_date->greaterThanOrEqualTo($from->startOfDay());
    }

    /**
     * @param  Served  $item
     */
    private function assign(Sanction $sanction, array $item): void
    {
        if ($item['owner'] === $sanction->id) {
            return;
        }

        if ($item['owner'] === null) {
            $sanction->servedMatches()->attach($item['match']->id);

            return;
        }

        DB::table('sanction_matches')
            ->where('sanction_id', $item['owner'])
            ->where('match_id', $item['match']->id)
            ->update(['sanction_id' => $sanction->id]);
    }

    private function playedAt(GameMatch $match, ?CarbonInterface $default): CarbonImmutable
    {
        return CarbonImmutable::instance($match->match_datetime ?? $match->scheduled_date ?? $default ?? now());
    }

    public function startNextToday(Sanction $closed): void
    {
        if ($closed->starts_on === null) {
            return;
        }

        $next = Sanction::query()
            ->where('player_id', $closed->player_id)
            ->where('tournament_id', $closed->tournament_id)
            ->where('status', SanctionStatus::ACTIVE)
            ->whereNull('starts_on')
            ->where('id', '>', $closed->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        $next?->forceFill(['starts_on' => today()])->save();
    }

    public function matchPlayed(GameMatch $match): void
    {
        $registrationIds = array_filter([$match->home_registration_id, $match->away_registration_id]);
        $playerIds = Sanction::query()
            ->where('tournament_id', $match->tournament_id)
            ->where('status', SanctionStatus::ACTIVE)
            ->whereIn('player_id', Roster::query()
                ->whereIn('registration_id', $registrationIds)
                ->where('status', RosterStatus::ACTIVE)
                ->select('player_id'))
            ->distinct()
            ->orderBy('player_id')
            ->pluck('player_id');

        foreach ($playerIds as $playerId) {
            $this->settle($this->int($playerId), (int) $match->tournament_id, $match);
        }
    }

    public function matchCleared(GameMatch $match): void
    {
        // Un partido anterior al módulo que se vuelve a jugar ya genera sanciones.
        if (! $match->generates_sanctions) {
            $match->forceFill(['generates_sanctions' => true])->save();
        }

        $playerIds = Sanction::query()
            ->whereHas('servedMatches', fn (Builder $served) => $served->whereKey($match->id))
            ->distinct()
            ->orderBy('player_id')
            ->pluck('player_id');

        DB::table('sanction_matches')->where('match_id', $match->id)->delete();

        foreach ($playerIds as $playerId) {
            $this->settle($this->int($playerId), (int) $match->tournament_id);
        }
    }

    public function syncCards(GameMatch $match): void
    {
        $match = GameMatch::query()->with('tournament')->findOrFail($match->id);
        $tournament = $match->tournament;

        if ($tournament === null || $match->status !== MatchStatus::PLAYED || ! $match->generates_sanctions) {
            return;
        }

        DB::transaction(function () use ($match, $tournament): void {
            // También los que solo tienen tarjetas anuladas: puede que haya que quitarles la sanción.
            $byPlayer = $this->cards()->where('match_id', $match->id)->orderBy('id')->get()->groupBy('player_id')->sortKeys();

            foreach ($byPlayer as $playerId => $cards) {
                $playerId = (int) $playerId;
                $this->lockPlayer($playerId);
                $registrationId = (int) $cards->first()?->registration_id;

                $this->syncRed($match, $playerId, $registrationId, $cards);
                $this->syncYellows($tournament, $match, $playerId, $registrationId);
                $this->settle($playerId, $tournament->id);
            }
        });
    }

    /**
     * @param  Collection<int, MatchEvent>  $cards  Tarjetas del jugador en el partido, con las anuladas
     */
    private function syncRed(GameMatch $match, int $playerId, int $registrationId, Collection $cards): void
    {
        $valid = $cards->where('is_voided', false);
        $doubleYellow = $valid->where('type', MatchEventType::YELLOW_CARD)->count() >= 2;
        $deserved = $doubleYellow || $valid->contains('type', MatchEventType::RED_CARD);
        $reason = $doubleYellow ? self::REASON_DOUBLE_YELLOW : self::REASON_RED;
        $key = "red:{$match->id}:{$playerId}";
        $sanction = $this->automatic($key);

        if (! $deserved) {
            $this->correct($sanction);

            return;
        }

        if ($sanction === null) {
            $this->createAutomatic($match, $playerId, $registrationId, SanctionOrigin::RED_CARD, $reason, $key);

            return;
        }

        $this->restore($sanction);

        // Llegó después la segunda amarilla (o se anuló); un motivo que escribió el administrador no se toca.
        if (in_array($sanction->reason, [self::REASON_RED, self::REASON_DOUBLE_YELLOW], true) && $sanction->reason !== $reason) {
            $sanction->forceFill(['reason' => $reason])->save();
        }
    }

    private function syncYellows(Tournament $tournament, GameMatch $match, int $playerId, int $registrationId): void
    {
        $limit = $tournament->yellow_card_limit;

        if ($limit === null || $limit < 1) {
            return;
        }

        $playoffs = $match->phase !== MatchPhase::REGULAR_STAGE;
        $prefix = "yellow:{$tournament->id}:{$playerId}:".($playoffs ? 'playoffs' : 'regular').':';
        $deserved = intdiv($this->yellows($tournament->id, $playerId, $playoffs, false), $limit);

        for ($number = 1; $number <= $deserved; $number++) {
            $sanction = $this->automatic($prefix.$number);

            if ($sanction === null) {
                $reason = $limit === 1 ? '1 amarilla' : "{$limit} amarillas";
                $this->createAutomatic($match, $playerId, $registrationId, SanctionOrigin::YELLOW_CARDS, $reason, $prefix.$number);
            } else {
                $this->restore($sanction);
            }
        }

        // Un resultado anulado no quita la sanción: para eso se cuentan también las amarillas de partidos por repetir.
        $kept = max($deserved, intdiv($this->yellows($tournament->id, $playerId, $playoffs, true), $limit));

        for ($number = $kept + 1; ($sanction = $this->automatic($prefix.$number)) !== null; $number++) {
            $this->correct($sanction);
        }
    }

    /**
     * Amarillas que se acumulan en la fase: las de un partido con doble amarilla no cuentan.
     */
    private function yellows(int $tournamentId, int $playerId, bool $playoffs, bool $withPending): int
    {
        return $this->cards()
            ->where('player_id', $playerId)
            ->where('type', MatchEventType::YELLOW_CARD)
            ->where('is_voided', false)
            ->whereHas('match', fn (Builder $match) => $match
                ->where('tournament_id', $tournamentId)
                ->where('phase', $playoffs ? '!=' : '=', MatchPhase::REGULAR_STAGE)
                ->where('generates_sanctions', true)
                ->whereIn('status', $withPending ? [MatchStatus::PLAYED, MatchStatus::SCHEDULED] : [MatchStatus::PLAYED]))
            ->get(['match_id'])
            ->countBy('match_id')
            ->filter(fn (int $cards) => $cards === 1)
            ->count();
    }

    /**
     * @return Builder<MatchEvent>
     */
    private function cards(): Builder
    {
        return MatchEvent::query()
            ->whereNotNull('player_id')
            ->whereIn('type', [MatchEventType::YELLOW_CARD, MatchEventType::RED_CARD]);
    }

    private function automatic(string $key): ?Sanction
    {
        return Sanction::query()->where('auto_key', $key)->lockForUpdate()->first();
    }

    private function createAutomatic(GameMatch $match, int $playerId, int $registrationId, SanctionOrigin $origin, string $reason, string $key): void
    {
        $sanction = new Sanction;
        $sanction->forceFill([
            'player_id' => $playerId,
            'tournament_id' => $match->tournament_id,
            'registration_id' => $registrationId,
            'match_id' => $match->id,
            'origin' => $origin,
            'duration_type' => SanctionDuration::MATCHES,
            'suspension_matches' => 1,
            'status' => SanctionStatus::ACTIVE,
            'reason' => $reason,
            'auto_key' => $key,
        ])->save();
    }

    /**
     * La tarjeta se anuló: la sanción ya no corresponde.
     */
    private function correct(?Sanction $sanction): void
    {
        if ($sanction === null || in_array($sanction->status, [SanctionStatus::LIFTED, SanctionStatus::EXPIRED], true)) {
            return;
        }

        if ($sanction->status === SanctionStatus::ACTIVE) {
            $this->startNextToday($sanction);
        }

        $sanction->forceFill(['status' => SanctionStatus::LIFTED, 'lift_reason' => self::REASON_CARD_CORRECTED, 'closed_at' => now()])->save();
    }

    /**
     * La tarjeta vuelve a ser válida. La que quitó un administrador se queda quitada.
     */
    private function restore(Sanction $sanction): void
    {
        if ($sanction->status !== SanctionStatus::LIFTED || $sanction->lifted_by_user_id !== null) {
            return;
        }

        $sanction->forceFill(['status' => SanctionStatus::ACTIVE, 'starts_on' => null, 'ends_on' => null, 'lift_reason' => null, 'closed_at' => null])->save();
    }

    public function closeTournament(Tournament $tournament): void
    {
        $active = fn () => Sanction::query()->where('tournament_id', $tournament->id)->where('status', SanctionStatus::ACTIVE);

        foreach ($active()->distinct()->orderBy('player_id')->pluck('player_id') as $playerId) {
            $this->settle($this->int($playerId), $tournament->id);
        }

        foreach ($active()->orderBy('id')->lockForUpdate()->get() as $sanction) {
            // Las de meses y de todo el torneo terminan con él; las de partidos y las que esperaban no se cumplieron.
            $completed = $sanction->starts_on !== null && $sanction->duration_type !== SanctionDuration::MATCHES;

            $sanction->forceFill([
                'status' => $completed ? SanctionStatus::COMPLETED : SanctionStatus::EXPIRED,
                'closed_at' => now(),
            ])->save();
        }
    }

    public function settleDue(): int
    {
        $due = Sanction::query()
            ->where('status', SanctionStatus::ACTIVE)
            ->where('duration_type', SanctionDuration::MONTHS)
            ->whereDate('ends_on', '<', today())
            ->whereHas('tournament', fn (Builder $tournament) => $tournament->whereIn('status', [TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS]))
            ->orderBy('id')
            ->get(['player_id', 'tournament_id'])
            ->unique(fn (Sanction $sanction) => "{$sanction->player_id}-{$sanction->tournament_id}");

        foreach ($due as $sanction) {
            $this->settle($sanction->player_id, $sanction->tournament_id);
        }

        return $due->count();
    }

    /**
     * Dos envíos simultáneos sobre el mismo jugador no se cruzan.
     */
    private function lockPlayer(int $playerId): void
    {
        Player::query()->withTrashed()->whereKey($playerId)->lockForUpdate()->first(['id']);
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
