<?php

namespace App\Http\Resources\Sanctions;

use App\Core\Enum\MatchPhase;
use App\Core\Enum\SanctionDuration;
use App\Models\GameMatch;
use App\Models\Roster;
use App\Models\Sanction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Sanction $resource
 */
class SanctionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sanction = $this->resource;
        $user = $sanction->player?->user;
        $roster = $sanction->player?->rosters->first(fn (Roster $row) => $row->registration_id === $sanction->registration_id);
        $isMatches = $sanction->duration_type === SanctionDuration::MATCHES;

        return [
            'id' => $sanction->id,
            'player' => [
                'id' => $sanction->player_id,
                'name' => trim("{$user?->first_name} {$user?->last_name}"),
                'user_code' => $user?->user_code,
                'photo_url' => $user?->photo_url,
            ],
            'registration_id' => $sanction->registration_id,
            'team_name' => $roster->team->name ?? $sanction->registration?->team?->name,
            'jersey_number' => $roster?->jersey_number,
            'origin' => $sanction->origin->value,
            'reason' => $sanction->reason,
            'match' => $sanction->match === null ? null : [
                'id' => $sanction->match->id,
                'label' => $this->matchLabel($sanction->match),
                'rival' => $this->rival($sanction->match, $sanction->registration_id),
            ],
            'duration_type' => $sanction->duration_type->value,
            'matches' => $isMatches ? $sanction->suspension_matches : null,
            'matches_served' => $sanction->getAttribute('served_matches_count') ?? 0,
            'months' => $sanction->suspension_months,
            'starts_on' => $sanction->starts_on?->toDateString(),
            'ends_on' => $sanction->ends_on?->toDateString(),
            'status' => $sanction->status->value,
            'is_waiting' => $sanction->isWaiting(),
            // Tiene otra que empieza al terminar esta.
            'has_next' => (bool) $sanction->getAttribute('has_next'),
            'closed_at' => $sanction->closed_at?->toIso8601String(),
            'lift_reason' => $sanction->lift_reason,
        ];
    }

    private function matchLabel(GameMatch $match): string
    {
        if ($match->phase === MatchPhase::REGULAR_STAGE) {
            return "Jornada {$match->matchday}";
        }

        return $match->phase->label().match ($match->leg) {
            1 => ' (ida)',
            2 => ' (vuelta)',
            default => '',
        };
    }

    private function rival(GameMatch $match, ?int $registrationId): ?string
    {
        return match ($registrationId) {
            null => null,
            $match->home_registration_id => $match->away?->team?->name,
            $match->away_registration_id => $match->home?->team?->name,
            default => null,
        };
    }
}
