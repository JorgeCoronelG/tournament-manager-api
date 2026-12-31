<?php

namespace Tests\Feature\Sanctions;

use App\Core\Enum\Message;
use App\Core\Enum\RegistrationStatus;
use App\Core\Enum\Role as RoleEnum;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\GameMatch;
use App\Models\PlayoffTie;
use App\Models\Roster;
use App\Models\Sanction;
use App\Models\Team;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Billing\InteractsWithBilling;
use Tests\TestCase;

class SanctionPanelTest extends TestCase
{
    use InteractsWithBilling, InteractsWithSanctions, RefreshDatabase;

    private GameMatch $origin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world();
        $this->origin = $this->playedWith('2026-11-01 10:00:00');
    }

    public function test_creates_a_sanction_and_lists_it(): void
    {
        Team::query()->whereKey($this->away->team_id)->update(['name' => 'San Pancho']);
        $this->player->user?->forceFill(['first_name' => 'Luis', 'last_name' => 'Ramírez Ortega', 'user_code' => 'ABC123'])->save();
        $id = $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 4, 'reason' => '  Insultos al árbitro '])->assertCreated()->json('id');
        $this->playedWith('2026-11-08 10:00:00');

        $this->getJson($this->url('/sanctions?per_page=5'), $this->header)->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0', [
                'id' => $id,
                'player' => ['id' => $this->player->id, 'name' => 'Luis Ramírez Ortega', 'user_code' => 'ABC123', 'photo_url' => $this->player->user?->photo_url],
                'registration_id' => $this->home->id,
                'team_name' => $this->home->team?->name,
                'jersey_number' => 9,
                'origin' => 'league',
                'reason' => 'Insultos al árbitro',
                'match' => ['id' => $this->origin->id, 'label' => 'Jornada 1', 'rival' => 'San Pancho'],
                'duration_type' => 'matches',
                'matches' => 4,
                'matches_served' => 1,
                'months' => null,
                'starts_on' => '2026-11-01',
                'ends_on' => null,
                'status' => 'active',
                'is_waiting' => false,
                'has_next' => false,
                'closed_at' => null,
                'lift_reason' => null,
            ]);
        $this->assertNotNull(Sanction::query()->findOrFail($id)->created_by_user_id);
    }

    public function test_filters_and_views(): void
    {
        $other = $this->playerIn($this->away, 5);
        $other->user?->forceFill(['first_name' => 'Pedro', 'last_name' => 'Soto', 'user_code' => 'ZZZ999'])->save();
        $first = $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 1])->json('id');
        $second = $this->sanction($this->origin, ['duration_type' => 'tournament'], $other)->json('id');
        $red = $this->playedWith('2026-11-08 10:00:00', 'red_card');
        $redId = Sanction::query()->where('match_id', $red->id)->firstOrFail()->id;

        $ids = fn (string $query) => $this->getJson($this->url("/sanctions?{$query}"), $this->header)->assertOk()->json('data.*.id');
        $this->assertSame([$redId, $second], $ids(''));
        $this->assertSame([$first], $ids('view=history'));
        $this->assertSame([$redId], $ids('origin=red_card'));
        $this->assertSame([$second], $ids("registration_id={$this->away->id}"));
        $this->assertSame([$second], $ids('search=zzz9'));
        $this->assertSame([$second], $ids('search=Pedro Soto'));

        $this->getJson($this->url('/sanctions?view=otra'), $this->header)->assertStatus(400);
        $this->getJson($this->url('/sanctions?origin=otro'), $this->header)->assertStatus(400);
    }

    public function test_validates_the_body(): void
    {
        $this->sanction($this->origin, ['duration_type' => 'matches'])->assertStatus(422)->assertJsonStructure(['error' => ['matches']]);
        $this->sanction($this->origin, ['duration_type' => 'months', 'months' => 0])->assertStatus(422)->assertJsonStructure(['error' => ['months']]);
        $this->sanction($this->origin, ['duration_type' => 'years'])->assertStatus(422)->assertJsonStructure(['error' => ['duration_type']]);
        $this->sanction($this->origin, ['duration_type' => 'tournament', 'reason' => '  '])->assertStatus(422)->assertJsonStructure(['error' => ['reason']]);
        $this->sanction($this->origin, ['duration_type' => 'tournament', 'reason' => str_repeat('a', 256)])->assertStatus(422)->assertJsonStructure(['error' => ['reason']]);
    }

    public function test_rejections(): void
    {
        $body = ['duration_type' => 'matches', 'matches' => 1];
        $this->sanction($this->match('2026-11-08 10:00:00'), $body)->assertStatus(422)->assertJsonPath('error', Message::SANCTION_MATCH_NOT_PLAYED);

        $outsider = $this->player();
        $this->sanction($this->origin, $body, $outsider)->assertStatus(422)->assertJsonPath('error', Message::SANCTION_PLAYER_NOT_IN_MATCH);

        $this->sanction($this->origin, ['duration_type' => 'tournament'])->assertCreated();
        $this->sanction($this->origin, $body)->assertStatus(422)->assertJsonPath('error', Message::SANCTION_PLAYER_SUSPENDED_TOURNAMENT);

        Roster::query()->where('player_id', $this->player->id)->update(['status' => RosterStatus::REMOVED]);
        $this->sanction($this->origin, $body)->assertStatus(422)->assertJsonPath('error', Message::SANCTION_PLAYER_NOT_IN_MATCH);
    }

    public function test_a_finished_tournament_is_read_only(): void
    {
        $id = $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 2])->json('id');
        $this->finish();

        $this->sanction($this->origin, ['duration_type' => 'tournament'])->assertStatus(422)->assertJsonPath('error', Message::SANCTION_TOURNAMENT_FINISHED);
        $this->edit($id, ['duration_type' => 'tournament'])->assertStatus(422)->assertJsonPath('error', Message::SANCTION_TOURNAMENT_FINISHED);
        $this->lift($id)->assertStatus(422)->assertJsonPath('error', Message::SANCTION_TOURNAMENT_FINISHED);
        $this->getJson($this->url('/sanctions?view=history'), $this->header)->assertOk()->assertJsonPath('data.0.status', 'expired');
    }

    public function test_players_to_sanction(): void
    {
        $suspended = $this->playerIn($this->home, 2);
        $whole = $this->playerIn($this->away, 3);
        $deleted = $this->playerIn($this->away, 4);
        $deleted->user?->delete();
        $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 1], $suspended)->assertCreated();
        $this->sanction($this->origin, ['duration_type' => 'tournament'], $whole)->assertCreated();

        $this->getJson($this->url("/matches/{$this->origin->id}/sanctionable-players"), $this->header)->assertOk()
            ->assertJsonPath('teams.0.registration_id', $this->home->id)
            ->assertJsonPath('teams.0.can_play', true)
            ->assertJsonPath('teams.0.players.*.id', [$suspended->id, $this->player->id])
            ->assertJsonPath('teams.0.players.*.suspension', ['active', null])
            ->assertJsonPath('teams.1.players.*.id', [$whole->id])
            ->assertJsonPath('teams.1.players.*.suspension', ['tournament']);
    }

    public function test_only_teams_that_keep_playing_in_the_playoffs(): void
    {
        [$third] = $this->registrationWithManager($this->tournament);
        [$final] = $this->playoffTie(1, $this->home, $third);
        $flags = fn (GameMatch $match) => collect($this->getJson($this->url('/matches'), $this->header)->assertOk()->json('data'))->firstWhere('id', $match->id);

        $this->assertTrue($flags($this->origin)['can_sanction']);
        $this->assertFalse($flags($final)['can_sanction']);
        $this->getJson($this->url("/matches/{$this->origin->id}/sanctionable-players"), $this->header)->assertOk()
            ->assertJsonPath('teams.0.can_play', true)->assertJsonPath('teams.1.can_play', false)->assertJsonPath('teams.1.players', []);
        $eliminated = $this->playerIn($this->away, 7);
        $this->sanction($this->origin, ['duration_type' => 'tournament'], $eliminated)->assertStatus(422)->assertJsonPath('error', Message::SANCTION_TEAM_OUT);

        // Con la final jugada, ni el campeón ni el subcampeón tienen más partidos.
        $this->play($final);
        $this->assertSame($this->home->id, PlayoffTie::query()->firstOrFail()->winner_registration_id);
        $this->assertFalse($flags($this->origin)['can_sanction']);
        $this->getJson($this->url('/playoffs'), $this->header)->assertOk()
            ->assertJsonPath('playoffs.0.group_id', $final->group_id);
        $this->sanction($this->origin, ['duration_type' => 'tournament'])->assertStatus(422)->assertJsonPath('error', Message::SANCTION_TEAMS_OUT);
    }

    public function test_matches_tell_how_many_sanctions_they_have(): void
    {
        $id = $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 1])->json('id');
        $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 1])->assertCreated();

        $this->getJson($this->url('/matches/schedule'), $this->header)->assertOk()
            ->assertJsonPath('groups.0.matchdays.0.matches.0.can_sanction', true)
            ->assertJsonPath('groups.0.matchdays.0.matches.0.sanctions_count', 2);

        $this->lift($id)->assertOk();
        $this->patchJson($this->url("/matches/{$this->origin->id}/result"), ['home_goals' => 1, 'away_goals' => 1], $this->header)->assertOk()
            ->assertJsonPath('can_sanction', true)->assertJsonPath('sanctions_count', 1);
    }

    public function test_the_first_leg_can_sanction_while_the_tie_is_open(): void
    {
        [$first] = $this->playoffTie(2);
        $this->travelTo($first->match_datetime);

        $this->patchJson($this->url("/matches/{$first->id}/result"), ['home_goals' => 2, 'away_goals' => 0], $this->header)->assertOk()
            ->assertJsonPath('can_sanction', true)
            ->assertJsonPath('tie.matches.0.can_sanction', true)
            ->assertJsonPath('tie.matches.1.can_sanction', false);
        $this->sanction($first, ['duration_type' => 'matches', 'matches' => 1])->assertCreated()
            ->assertJsonPath('match.label', 'Final (ida)');
    }

    public function test_a_withdrawn_team_cannot_be_sanctioned(): void
    {
        $this->away->forceFill(['status' => RegistrationStatus::WITHDRAWN])->save();

        $this->getJson($this->url("/matches/{$this->origin->id}/sanctionable-players"), $this->header)->assertOk()
            ->assertJsonPath('teams.0.can_play', true)->assertJsonPath('teams.1.can_play', false);
    }

    public function test_edits_an_automatic_one_with_the_served_matches_as_minimum(): void
    {
        $this->playedWith('2026-11-08 10:00:00', 'red_card');
        $id = Sanction::query()->firstOrFail()->id;
        $this->edit($id, ['duration_type' => 'matches', 'matches' => 3, 'reason' => 'Agresión'])->assertOk()
            ->assertJsonPath('matches', 3)->assertJsonPath('origin', 'red_card')->assertJsonPath('reason', 'Agresión');
        $this->playedWith('2026-11-15 10:00:00');
        $this->playedWith('2026-11-22 10:00:00');

        $this->edit($id, ['duration_type' => 'matches', 'matches' => 1])->assertStatus(422)
            ->assertJsonPath('error.matches.0', 'Debe ser 2 o más: ya cumplió 2 partidos');
        $this->edit($id, ['duration_type' => 'matches', 'matches' => 2, 'reason' => ''])->assertStatus(422)->assertJsonStructure(['error' => ['reason']]);
        $this->edit($id, ['duration_type' => 'matches', 'matches' => 2])->assertOk()->assertJsonPath('status', 'completed');

        // En el historial ya no se edita ni se quita.
        $this->edit($id, ['duration_type' => 'matches', 'matches' => 5])->assertStatus(422)->assertJsonPath('error', Message::SANCTION_NOT_ACTIVE);
        $this->lift($id)->assertStatus(422)->assertJsonPath('error', Message::SANCTION_NOT_ACTIVE);
    }

    public function test_months_count_from_the_change_or_from_the_start_they_already_had(): void
    {
        $id = $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 2])->json('id');
        $this->travelTo('2026-12-10 10:00:00');
        $this->edit($id, ['duration_type' => 'months', 'months' => 3])->assertOk()
            ->assertJsonPath('starts_on', '2026-12-10')->assertJsonPath('ends_on', '2027-03-10')->assertJsonPath('matches', null);

        $this->travelTo('2027-02-01 10:00:00');
        $this->edit($id, ['duration_type' => 'months', 'months' => 2])->assertOk()
            ->assertJsonPath('starts_on', '2026-12-10')->assertJsonPath('ends_on', '2027-02-10');
        $this->edit($id, ['duration_type' => 'months', 'months' => 1])->assertStatus(422)->assertJsonPath('error.months.0', Message::SANCTION_MONTHS_IN_PAST);
    }

    public function test_lifting_keeps_it_in_the_history_and_starts_the_next_one_today(): void
    {
        $first = $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 5])->json('id');
        $second = $this->sanction($this->origin, ['duration_type' => 'months', 'months' => 1])->assertJsonPath('is_waiting', true)->json('id');
        $this->getJson($this->url('/sanctions'), $this->header)
            ->assertJsonPath('data.0.has_next', false)->assertJsonPath('data.1.has_next', true);

        $this->travelTo('2026-12-01 10:00:00');
        $this->postJson($this->url("/sanctions/{$first}/lift"), ['reason' => ''], $this->header)->assertStatus(422)->assertJsonStructure(['error' => ['reason']]);
        $this->lift($first)->assertOk()->assertJsonPath('status', 'lifted')->assertJsonPath('lift_reason', 'Se revisó el video');

        $this->assertDatabaseHas('sanctions', ['id' => $first, 'status' => 'lifted']);
        $this->assertNotNull($this->find($first)->lifted_by_user_id);
        $this->assertSame('2026-12-01', $this->find($second)->starts_on?->toDateString());
        $this->assertSame('2027-01-01', $this->find($second)->ends_on?->toDateString());
    }

    public function test_lifting_one_that_waits_does_not_change_the_current_one(): void
    {
        $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 5])->assertCreated();
        $second = $this->sanction($this->origin, ['duration_type' => 'tournament'])->json('id');
        $this->lift($second)->assertOk();

        $this->assertSame(['active:0', 'lifted:0'], $this->states());
    }

    public function test_permissions(): void
    {
        $id = $this->sanction($this->origin, ['duration_type' => 'matches', 'matches' => 5])->json('id');
        $body = ['duration_type' => 'tournament', 'reason' => 'Agresión'];

        // Partido o sanción de otro torneo.
        $sibling = Tournament::factory()->create(['league_id' => $this->league->id, 'status' => TournamentStatus::IN_PROGRESS]);
        $other = "/api/leagues/{$this->league->id}/tournaments/{$sibling->id}";
        $this->putJson("{$other}/sanctions/{$id}", $body, $this->header)->assertNotFound();
        $this->postJson("{$other}/sanctions/{$id}/lift", $body, $this->header)->assertNotFound();
        $this->getJson("{$other}/matches/{$this->origin->id}/sanctionable-players", $this->header)->assertNotFound();
        $this->postJson("{$other}/matches/{$this->origin->id}/sanctions", $body + ['player_id' => $this->player->id], $this->header)->assertNotFound();

        $this->app['auth']->forgetGuards();
        [, $foreign] = $this->leagueWithAdminHeader();
        $this->getJson($this->url('/sanctions'), $foreign)->assertForbidden();
        $this->putJson($this->url("/sanctions/{$id}"), $body, $foreign)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson($this->url('/sanctions'), $this->headerForRole(RoleEnum::PLAYER))->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson($this->url('/sanctions'), $this->headerForRole(RoleEnum::SUPERADMIN))->assertOk();
    }

    public function test_a_tournament_suspended_by_payments_is_blocked(): void
    {
        $tournament = $this->billedTournament('2026-10-01', [], $this->league);

        $this->getJson("/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/sanctions", $this->header)
            ->assertForbidden()->assertJsonPath('error.code', 'billing_overdue');
    }

    public function test_sanctions_do_not_follow_the_player_to_the_next_tournament(): void
    {
        $this->sanction($this->origin, ['duration_type' => 'tournament'])->assertCreated();
        $this->finish();
        $this->tournament = Tournament::factory()->create(['league_id' => $this->league->id, 'status' => TournamentStatus::IN_PROGRESS]);
        [$this->home] = $this->registrationWithManager($this->tournament);
        [$this->away] = $this->registrationWithManager($this->tournament);
        $this->rosterRow($this->home, $this->player, RosterStatus::ACTIVE, 9);

        $this->assertSame('eligible', $this->eligibility($this->match('2026-12-20 10:00:00')));
    }
}
