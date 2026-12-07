<?php

namespace App\Http\Requests\Billing;

use App\Core\Enum\Message;
use App\Models\Tournament;
use Closure;

/**
 * Filtros por liga y torneo, comunes a la lista del mes y a los próximos cobros.
 */
trait ValidatesBillingFilters
{
    /**
     * @return array<string, mixed>
     */
    private function filterRules(): array
    {
        return [
            'league_id' => ['nullable', 'integer', 'exists:leagues,id'],
            'tournament_id' => ['nullable', 'integer', $this->billableTournament()],
        ];
    }

    private function billableTournament(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $tournament = is_numeric($value) ? Tournament::query()->find((int) $value) : null;

            if ($tournament === null || ! $tournament->isBillable()) {
                $fail(Message::BILLING_FILTER_TOURNAMENT_NOT_BILLABLE);

                return;
            }

            if ($this->leagueId() !== null && $tournament->league_id !== $this->leagueId()) {
                $fail($this->otherLeagueMessage());
            }
        };
    }

    protected function otherLeagueMessage(): string
    {
        return Message::BILLING_FILTER_TOURNAMENT_OTHER_LEAGUE;
    }

    public function leagueId(): ?int
    {
        return $this->filled('league_id') ? $this->integer('league_id') : null;
    }

    public function tournamentId(): ?int
    {
        return $this->filled('tournament_id') ? $this->integer('tournament_id') : null;
    }
}
