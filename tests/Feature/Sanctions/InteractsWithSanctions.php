<?php

namespace Tests\Feature\Sanctions;

use App\Core\Enum\LeagueRefereeStatus;
use App\Core\Enum\Role as RoleEnum;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\TournamentGroupType;
use App\Core\Enum\TournamentStatus;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\LeagueReferee;
use App\Models\MatchEvent;
use App\Models\Player;
use App\Models\PlayoffTie;
use App\Models\Registration;
use App\Models\Sanction;
use App\Models\Tournament;
use App\Models\TournamentGroup;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Rosters\InteractsWithRosters;

/**
 * Torneo en curso con dos equipos y un jugador en el local. Los resultados y las sanciones pasan por el API.
 */
trait InteractsWithSanctions
{
    use InteractsWithRosters;

    private League $league;

    private Tournament $tournament;

    /** @var array<string, string> */
    private array $header;

    private Registration $home;

    private Registration $away;

    private Player $player;

    private int $matchday = 0;

    private function world(?int $yellowLimit = null): void
    {
        // Los escenarios avanzan meses con la misma sesión.
        config(['sanctum.expiration' => null]);
        [$this->league, $this->header] = $this->leagueWithAdminHeader();
        $this->tournament = Tournament::factory()->create([
            'league_id' => $this->league->id, 'status' => TournamentStatus::IN_PROGRESS, 'yellow_card_limit' => $yellowLimit,
        ]);
        $groupId = $this->tournament->groups()->firstOrFail()->id;
        [$this->home] = $this->registrationWithManager($this->tournament);
        [$this->away] = $this->registrationWithManager($this->tournament);
        Registration::query()->whereKey([$this->home->id, $this->away->id])->update(['group_id' => $groupId]);
        $this->player = $this->playerIn($this->home, 9);
    }

    private function playerIn(Registration $registration, int $jersey): Player
    {
        $player = $this->player();
        $this->rosterRow($registration, $player, RosterStatus::ACTIVE, $jersey);

        return $player;
    }

    private function url(string $path = ''): string
    {
        return "/api/leagues/{$this->league->id}/tournaments/{$this->tournament->id}{$path}";
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function match(?string $at, array $attributes = []): GameMatch
    {
        $match = new GameMatch;
        $match->forceFill($attributes + [
            'tournament_id' => $this->tournament->id,
            'group_id' => $this->home->refresh()->group_id,
            'home_registration_id' => $this->home->id,
            'away_registration_id' => $this->away->id,
            'phase' => 'regular_stage',
            'matchday' => ++$this->matchday,
            'match_datetime' => $at,
            'status' => 'scheduled',
        ])->save();

        return $match;
    }

    private function card(GameMatch $match, string $type, ?Player $player = null, bool $voided = false): MatchEvent
    {
        $event = new MatchEvent;
        $event->forceFill([
            'client_uuid' => (string) Str::uuid(), 'match_id' => $match->id, 'registration_id' => $this->home->id,
            'player_id' => ($player ?? $this->player)->id, 'type' => $type, 'recorded_by_user_id' => User::factory()->create()->id,
            'recorded_at' => now(), 'is_voided' => $voided,
        ])->save();

        return $event;
    }

    /**
     * Guarda el marcador al día siguiente del partido (o ahora, si no tiene fecha).
     */
    private function play(GameMatch $match, bool $sameMoment = false): void
    {
        if (! $sameMoment && $match->match_datetime !== null) {
            $this->travelTo($match->match_datetime->copy()->addHours(3));
        }

        $this->patchJson($this->url("/matches/{$match->id}/result"), ['home_goals' => 2, 'away_goals' => 1], $this->header)->assertOk();
    }

    private function clear(GameMatch $match): void
    {
        $this->deleteJson($this->url("/matches/{$match->id}/result"), [], $this->header)->assertOk();
    }

    /**
     * Partido jugado con las tarjetas indicadas del jugador.
     */
    private function playedWith(string $at, string ...$cards): GameMatch
    {
        $match = $this->match($at);

        foreach ($cards as $card) {
            $this->card($match, $card);
        }

        $this->play($match);

        return $match;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function sanction(GameMatch $match, array $body, ?Player $player = null): TestResponse
    {
        return $this->postJson($this->url("/matches/{$match->id}/sanctions"), $body + ['player_id' => ($player ?? $this->player)->id, 'reason' => 'Insultos al árbitro'], $this->header);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function edit(int $sanctionId, array $body): TestResponse
    {
        return $this->putJson($this->url("/sanctions/{$sanctionId}"), $body + ['reason' => 'Insultos al árbitro'], $this->header);
    }

    private function lift(int $sanctionId): TestResponse
    {
        return $this->postJson($this->url("/sanctions/{$sanctionId}/lift"), ['reason' => 'Se revisó el video'], $this->header);
    }

    private function find(int $id): Sanction
    {
        return Sanction::query()->withCount('servedMatches')->findOrFail($id);
    }

    /**
     * Estado de las sanciones del jugador en orden: «estado:cumplidos», y «waiting» si espera.
     *
     * @return list<string>
     */
    private function states(?Player $player = null): array
    {
        return Sanction::query()->where('player_id', ($player ?? $this->player)->id)->withCount('servedMatches')->orderBy('id')->get()
            ->map(fn (Sanction $sanction) => ($sanction->isWaiting() ? 'waiting' : $sanction->status->value).':'.$sanction->served_matches_count)
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function refereeOf(GameMatch ...$matches): array
    {
        $referee = User::factory()->create(['user_code' => Str::upper(Str::random(8)), 'email_verified_at' => now()]);
        $referee->roles()->attach($this->createRole(RoleEnum::REFEREE));
        LeagueReferee::factory()->create(['league_id' => $this->league->id, 'user_id' => $referee->id, 'status' => LeagueRefereeStatus::ACTIVE]);

        foreach ($matches as $match) {
            $match->forceFill(['referee_user_id' => $referee->id])->save();
        }

        return $this->headerFor($referee);
    }

    /**
     * @return array<string, string>
     */
    private function headerFor(User $user): array
    {
        $this->app['auth']->forgetGuards();

        return $this->authHeader($user->createToken('t')->plainTextToken) + ['Accept' => 'application/json'];
    }

    private function eligibility(GameMatch $match): string
    {
        $header = $this->refereeOf($match);
        $players = collect($this->getJson("/api/referee/matches/{$match->id}/rosters", $header)->assertOk()->json('teams.0.players'));
        $this->app['auth']->forgetGuards();

        return $players->firstWhere('player_id', $this->player->id)['eligibility'];
    }

    /**
     * Pasa el torneo a liguilla con un solo cruce entre los dos equipos.
     *
     * @return list<GameMatch>
     */
    private function playoffTie(int $legs, ?Registration $home = null, ?Registration $away = null): array
    {
        $home ??= $this->home;
        $away ??= $this->away;
        $this->tournament->forceFill(['status' => TournamentStatus::PLAYOFFS])->save();
        $group = new TournamentGroup;
        $group->forceFill(['tournament_id' => $this->tournament->id, 'name' => 'Liguilla', 'type' => TournamentGroupType::PLAYOFF])->save();
        $tie = new PlayoffTie;
        $tie->forceFill([
            'group_id' => $group->id, 'round_index' => 1, 'bracket_position' => 1,
            'registration_a_id' => $home->id, 'registration_b_id' => $away->id, 'seed_a' => 1, 'seed_b' => 2,
        ])->save();

        return array_map(fn (int $leg) => $this->match("2026-12-0{$leg} 10:00:00", [
            'group_id' => $group->id, 'tie_id' => $tie->id, 'phase' => 'final', 'matchday' => null, 'round_index' => 1, 'bracket_position' => 1,
            'leg' => $legs === 1 ? null : $leg, 'home_registration_id' => $home->id, 'away_registration_id' => $away->id,
        ]), range(1, $legs));
    }

    private function finish(): void
    {
        $this->patchJson($this->url('/status'), ['status' => 'finished'], $this->header)->assertOk();
    }
}
