<?php

namespace App\Services;

use App\Contracts\Repositories\MatchRepositoryInterface;
use App\Contracts\Services\MatchOutcomeServiceInterface;
use App\Contracts\Services\SanctionProgressServiceInterface;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\WalkoverCause;
use App\Models\GameMatch;
use Closure;
use Illuminate\Support\Facades\DB;

class MatchOutcomeService implements MatchOutcomeServiceInterface
{
    public function __construct(
        protected MatchRepositoryInterface $matchRepository,
        protected SanctionProgressServiceInterface $sanctions,
    ) {}

    public function setResult(GameMatch $match, ?int $homeScore, ?int $awayScore, ?int $homePenalties = null, ?int $awayPenalties = null): GameMatch
    {
        return $this->save($match, fn () => $this->matchRepository->setResult($match, $homeScore, $awayScore, $homePenalties, $awayPenalties));
    }

    public function markWalkover(GameMatch $match, int $homeScore, int $awayScore, int $loserRegistrationId, WalkoverCause $cause, ?int $userId, ?string $reason): GameMatch
    {
        return $this->save($match, fn () => $this->matchRepository->markWalkover($match, $homeScore, $awayScore, $loserRegistrationId, $cause, $userId, $reason));
    }

    /**
     * @param  Closure(): GameMatch  $store
     */
    private function save(GameMatch $match, Closure $store): GameMatch
    {
        return DB::transaction(function () use ($match, $store): GameMatch {
            $wasPlayed = $match->status === MatchStatus::PLAYED;
            $saved = $store();

            if ($saved->status !== MatchStatus::PLAYED) {
                $this->sanctions->matchCleared($saved);

                return $saved;
            }

            // Corregir el marcador de un partido ya jugado no lo cuenta otra vez.
            if (! $wasPlayed) {
                $this->sanctions->matchPlayed($saved);
            }

            $this->sanctions->syncCards($saved);

            return $saved;
        });
    }
}
