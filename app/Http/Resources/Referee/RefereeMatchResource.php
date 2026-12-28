<?php

namespace App\Http\Resources\Referee;

use App\Http\Resources\Feed\FeedMatchResource;
use App\Models\GameMatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Partido en la lista del árbitro. `knockout` le dice a la app si un empate se define con penales y, en la vuelta,
 * cuántos goles trae cada equipo de la ida (ya acomodados como local y visitante de este partido).
 *
 * @property GameMatch $resource
 */
class RefereeMatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $match = $this->resource;
        $tournament = $match->tournament;

        // La misma tarjeta de Inicio (grupo, ida o vuelta, global y ganador), sin la línea del árbitro (es él mismo) ni
        // el marcador en vivo, que sale de su propio celular.
        $card = array_diff_key((new FeedMatchResource($match))->toArray($request), ['referee' => true, 'live' => true]);

        return array_merge($card, [
            'tournament' => [
                'id' => $tournament?->id,
                'name' => $tournament?->name,
                'status' => $tournament?->status->value,
                'match_duration_minutes' => $tournament?->match_duration_minutes,
            ],
            'knockout' => $this->knockout($match),
        ]);
    }

    /**
     * @return array{legs: int, leg: int|null, first_leg: array{home_goals: int, away_goals: int}|null}|null
     */
    private function knockout(GameMatch $match): ?array
    {
        $tie = $match->tie;

        if ($tie === null) {
            return null;
        }

        $legs = $tie->matches->count();
        $first = $tie->matches->first();
        $firstLeg = null;

        if ($legs === 2 && $match->leg === 2 && $first instanceof GameMatch && $first->home_score !== null) {
            $sameHome = $first->home_registration_id === $match->home_registration_id;
            $firstLeg = [
                'home_goals' => (int) ($sameHome ? $first->home_score : $first->away_score),
                'away_goals' => (int) ($sameHome ? $first->away_score : $first->home_score),
            ];
        }

        return ['legs' => $legs, 'leg' => $match->leg, 'first_leg' => $firstLeg];
    }
}
