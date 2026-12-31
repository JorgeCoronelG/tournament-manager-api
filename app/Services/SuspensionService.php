<?php

namespace App\Services;

use App\Contracts\Services\SuspensionServiceInterface;
use App\Core\Enum\SanctionDuration;
use App\Core\Enum\SanctionStatus;
use App\Models\Sanction;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class SuspensionService implements SuspensionServiceInterface
{
    public function suspended(int $tournamentId, array $playerIds, ?CarbonInterface $on = null, ?int $matchId = null): array
    {
        if ($playerIds === []) {
            return [];
        }

        $date = CarbonImmutable::instance($on ?? now())->startOfDay();
        $byPlayer = Sanction::query()
            ->where('tournament_id', $tournamentId)
            ->where('status', SanctionStatus::ACTIVE)
            ->whereIn('player_id', $playerIds)
            ->when($matchId !== null, fn ($query) => $query->where(fn ($own) => $own->whereNull('match_id')->orWhere('match_id', '!=', $matchId)))
            ->withCount('servedMatches')
            ->orderBy('id')
            ->get()
            ->groupBy('player_id');

        $result = [];

        foreach ($byPlayer as $playerId => $sanctions) {
            $suspension = $this->suspensionOn($sanctions, $date);

            if ($suspension !== null) {
                $result[(int) $playerId] = $suspension;
            }
        }

        return $result;
    }

    /**
     * La sanción que le toca en la fecha. Una de meses que para entonces ya venció deja su lugar a la siguiente.
     *
     * @param  Collection<int, Sanction>  $sanctions  Activas del jugador, en el orden en que se cumplen
     * @return array{type: string, matches_left: int|null, ends_on: string|null}|null
     */
    private function suspensionOn(Collection $sanctions, CarbonImmutable $date): ?array
    {
        $previousEnd = $date;

        foreach ($sanctions->values() as $index => $sanction) {
            $endsOn = null;

            if ($sanction->duration_type === SanctionDuration::MONTHS) {
                $endsOn = $sanction->ends_on ?? $previousEnd->addMonthsNoOverflow((int) $sanction->suspension_months);

                if ($endsOn->lessThan($date)) {
                    $previousEnd = $endsOn;

                    continue;
                }
            }

            $pending = $sanctions->slice($index);
            $onlyMatches = $pending->every(fn (Sanction $item) => $item->duration_type === SanctionDuration::MATCHES);

            return [
                'type' => $sanction->duration_type->value,
                'matches_left' => $onlyMatches ? (int) $pending->sum(fn (Sanction $item) => max($item->suspension_matches - $this->served($item), 0)) : null,
                'ends_on' => $endsOn?->toDateString(),
            ];
        }

        return null;
    }

    private function served(Sanction $sanction): int
    {
        $count = $sanction->getAttribute('served_matches_count');

        return is_numeric($count) ? (int) $count : 0;
    }
}
