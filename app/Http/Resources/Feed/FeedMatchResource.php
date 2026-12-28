<?php

namespace App\Http\Resources\Feed;

use App\Models\GameMatch;
use App\Models\Registration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Partido en Inicio de la app móvil (todos los roles): sin QR ni datos personales; del árbitro solo su nombre.
 *
 * @property GameMatch $resource
 */
class FeedMatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $match = $this->resource;
        $tournament = $match->tournament;
        $league = $tournament?->league;

        return [
            'id' => $match->id,
            'league' => ['id' => $league?->id, 'name' => $league?->name],
            'tournament' => ['id' => $tournament?->id, 'name' => $tournament?->name],
            'phase' => $match->phase->value,
            'matchday' => $match->matchday,
            'leg' => $match->leg,
            'match_datetime' => $match->match_datetime?->toIso8601String(),
            'status' => $match->status->value,
            'is_walkover' => $match->is_walkover,
            'field' => $match->field === null ? null : ['id' => $match->field->id, 'name' => $match->field->name],
            'home' => $this->side($match->home),
            'away' => $this->side($match->away),
            'home_score' => $match->home_score,
            'away_score' => $match->away_score,
            'home_penalties' => $match->home_penalties,
            'away_penalties' => $match->away_penalties,
            // Partido en curso según el celular del árbitro; `status` sigue en scheduled por las apps ya instaladas.
            'live' => $this->live($match),
            // Rediseño de Inicio (Jorge, 17 dic 2026): grupo o liguilla, árbitro, global y ganador del cruce.
            'group' => $this->group($match),
            'referee' => $match->referee === null ? null : ['name' => trim($match->referee->first_name.' '.$match->referee->last_name)],
            'aggregate' => $this->aggregate($match),
            'winner_registration_id' => $this->winner($match),
            'decided_by' => $this->winner($match) === null ? null : $match->tie?->decided_by,
        ];
    }

    /**
     * @return array{started_at: string|null, period: string|null, home_score: int, away_score: int}|null
     */
    private function live(GameMatch $match): ?array
    {
        if (! $match->relationLoaded('liveGoals') || ! $match->isLive()) {
            return null;
        }

        $score = $match->liveScore();

        return [
            'started_at' => $match->started_at?->toIso8601String(),
            'period' => $match->live_period?->value,
            'home_score' => $score['home'],
            'away_score' => $score['away'],
        ];
    }

    /**
     * Fase regular: el grupo y si el torneo tiene más de uno (la píldora "Grupo A" solo sale entonces).
     * Liguilla: su nombre ("Campeonato", "Recopa").
     *
     * @return array{name: string, type: string, show: bool}|null
     */
    private function group(GameMatch $match): ?array
    {
        $group = $match->group;

        if ($group === null) {
            return null;
        }

        $type = $group->type->value;
        $count = $match->tournament?->getAttribute('regular_groups_count');

        return [
            'name' => $group->name,
            'type' => $type,
            'show' => $type !== 'regular_stage' || (is_numeric($count) && (int) $count > 1),
        ];
    }

    /**
     * Global de un cruce de ida y vuelta, en la vuelta y con los dos partidos jugados.
     *
     * @return array{home: int, away: int}|null
     */
    private function aggregate(GameMatch $match): ?array
    {
        if ($match->leg !== 2 || $match->tie === null || $match->home_score === null || $match->away_score === null) {
            return null;
        }

        $home = 0;
        $away = 0;

        foreach ($match->tie->matches as $leg) {
            if ($leg->home_score === null || $leg->away_score === null) {
                return null;
            }

            foreach ([[$leg->home_registration_id, (int) $leg->home_score], [$leg->away_registration_id, (int) $leg->away_score]] as [$registrationId, $goals]) {
                if ($registrationId === $match->home_registration_id) {
                    $home += $goals;
                } elseif ($registrationId === $match->away_registration_id) {
                    $away += $goals;
                }
            }
        }

        return ['home' => $home, 'away' => $away];
    }

    /**
     * Ganador del cruce de liguilla, solo en el partido que lo decide (partido único o vuelta).
     */
    private function winner(GameMatch $match): ?int
    {
        if ($match->tie === null || $match->leg === 1) {
            return null;
        }

        return $match->tie->winner_registration_id;
    }

    /**
     * @return array{registration_id: int, team: array{id: int|null, name: string|null, logo_url: string|null}}|null
     */
    private function side(?Registration $registration): ?array
    {
        if ($registration === null) {
            return null;
        }

        $team = $registration->team;

        return [
            'registration_id' => $registration->id,
            'team' => ['id' => $team?->id, 'name' => $team?->name, 'logo_url' => $team?->logoUrl()],
        ];
    }
}
