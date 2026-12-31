<?php

namespace Tests\Feature\Sanctions;

use App\Core\Enum\RosterStatus;
use App\Models\Roster;
use App\Models\Sanction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SanctionProgressTest extends TestCase
{
    use InteractsWithSanctions, RefreshDatabase;

    public function test_every_match_of_the_team_counts_also_walkovers_won_and_lost(): void
    {
        $this->world();
        $origin = $this->playedWith('2026-11-01 10:00:00');
        $id = $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 3])->assertCreated()->json('id');

        $this->play($this->match('2026-11-08 10:00:00'));

        foreach ([$this->away, $this->home] as $day => $loser) {
            $match = $this->match('2026-11-'.(15 + $day).' 10:00:00');
            $this->travelTo($match->match_datetime);
            $this->postJson($this->url("/matches/{$match->id}/walkover"), ['loser_registration_id' => $loser->id], $this->header)->assertOk();
        }

        $sanction = $this->find($id);
        $this->assertSame('completed', $sanction->status->value);
        $this->assertSame(3, $sanction->served_matches_count);
        $this->assertNotNull($sanction->closed_at);
    }

    public function test_the_origin_and_an_earlier_match_captured_late_do_not_count(): void
    {
        $this->world();
        $earlier = $this->match('2026-10-31 10:00:00');
        $origin = $this->playedWith('2026-11-01 10:00:00', 'red_card');
        $this->play($earlier, true);
        $this->play($origin, true);
        $this->assertSame(['active:0'], $this->states());

        // Sin fecha sí cuenta.
        $this->play($this->match(null), true);
        $this->assertSame(['completed:1'], $this->states());
    }

    public function test_a_red_card_synced_late_counts_the_matches_after_its_match(): void
    {
        $this->world();
        $origin = $this->match('2026-11-01 10:00:00');
        $this->card($origin, 'red_card');
        $next = $this->match('2026-11-03 10:00:00');
        $this->travelTo('2026-11-05 10:00:00');
        $this->play($origin, true);
        $this->play($next, true);

        $this->assertSame(['completed:1'], $this->states());
    }

    public function test_a_league_sanction_ignores_matches_played_before_it_was_given(): void
    {
        $this->world();
        $late = $this->match('2026-11-02 10:00:00');
        $origin = $this->playedWith('2026-11-01 10:00:00');
        $this->travelTo('2026-11-04 10:00:00');
        $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 1])->assertCreated();
        $this->play($late, true);

        $this->assertSame(['active:0'], $this->states());
    }

    public function test_editing_a_result_does_not_count_twice_and_clearing_it_discounts_it(): void
    {
        $this->world();
        $origin = $this->playedWith('2026-11-01 10:00:00');
        $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 2])->assertCreated();
        $next = $this->playedWith('2026-11-08 10:00:00');
        $this->play($next);
        $this->assertSame(['active:1'], $this->states());

        $last = $this->playedWith('2026-11-15 10:00:00');
        $this->assertSame(['completed:2'], $this->states());

        $this->clear($last);
        $this->assertSame(['active:1'], $this->states());
        $this->assertNull(Sanction::query()->firstOrFail()->closed_at);
    }

    public function test_clearing_moves_a_later_match_to_the_first_sanction(): void
    {
        $this->world();
        $origin = $this->playedWith('2026-11-01 10:00:00', 'red_card');
        $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 2])->assertCreated();
        $first = $this->playedWith('2026-11-08 10:00:00');
        $second = $this->playedWith('2026-11-15 10:00:00');
        $this->assertSame(['completed:1', 'active:1'], $this->states());

        $this->clear($first);
        $this->assertSame(['completed:1', 'active:0'], $this->states());
        $this->assertDatabaseHas('sanction_matches', ['sanction_id' => Sanction::query()->orderBy('id')->firstOrFail()->id, 'match_id' => $second->id]);
        $this->assertSame('2026-11-15', Sanction::query()->orderByDesc('id')->firstOrFail()->starts_on?->toDateString());
    }

    public function test_only_players_with_an_active_roster_serve(): void
    {
        $this->world();
        $origin = $this->playedWith('2026-11-01 10:00:00');
        $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 2])->assertCreated();
        Roster::query()->where('player_id', $this->player->id)->update(['status' => RosterStatus::REMOVED]);
        $this->playedWith('2026-11-08 10:00:00');

        $this->assertSame(['active:0'], $this->states());
    }

    public function test_months_after_matches_start_when_the_first_one_ends(): void
    {
        $this->world();
        $this->playedWith('2026-12-27 10:00:00', 'red_card');
        $this->travelTo('2026-12-30 12:00:00');
        $id = $this->sanction($this->tournament->matches()->firstOrFail(), ['duration_type' => 'months', 'months' => 2])
            ->assertCreated()->assertJsonPath('is_waiting', true)->assertJsonPath('starts_on', null)->assertJsonPath('ends_on', null)->json('id');
        $this->assertSame(['active:0', 'waiting:0'], $this->states());

        $this->playedWith('2027-01-03 10:00:00');

        $sanction = $this->find($id);
        $this->assertSame(['completed:1', 'active:0'], $this->states());
        $this->assertSame('2027-01-03', $sanction->starts_on?->toDateString());
        $this->assertSame('2027-03-03', $sanction->ends_on?->toDateString());
    }

    public function test_months_end_on_a_short_month_and_the_daily_command_starts_the_next_one(): void
    {
        $this->world();
        $origin = $this->playedWith('2026-12-31 10:00:00');
        $this->sanction($origin, ['duration_type' => 'months', 'months' => 2])->assertCreated()->assertJsonPath('ends_on', '2027-02-28');
        $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 1])->assertCreated()->assertJsonPath('is_waiting', true);

        // Ese día todavía está suspendido, y el partido no cuenta para la siguiente.
        $lastDay = $this->playedWith('2027-02-28 10:00:00');
        $this->artisan('sanctions:settle')->assertSuccessful();
        $this->assertSame(['active:0', 'waiting:0'], $this->states());

        $this->travelTo('2027-03-01 00:10:00');
        $this->artisan('sanctions:settle')->expectsOutput('sanctions:settle: 1 jugadores actualizados.')->assertSuccessful();
        $this->artisan('sanctions:settle')->expectsOutput('sanctions:settle: 0 jugadores actualizados.')->assertSuccessful();
        $this->assertSame(['completed:0', 'active:0'], $this->states());
        $this->assertSame('2027-02-28', Sanction::query()->orderByDesc('id')->firstOrFail()->starts_on?->toDateString());

        $this->clear($lastDay);
        $this->play($lastDay, true);
        $this->assertSame(['completed:0', 'active:0'], $this->states());

        $this->playedWith('2027-03-07 10:00:00');
        $this->assertSame(['completed:0', 'completed:1'], $this->states());
    }

    public function test_finishing_the_tournament_closes_every_kind(): void
    {
        $this->world();
        $origin = $this->playedWith('2026-11-01 10:00:00');
        $matches = $this->player;
        $months = $this->playerIn($this->home, 10);
        $whole = $this->playerIn($this->away, 11);
        $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 5], $matches)->assertCreated();
        $this->sanction($origin, ['duration_type' => 'months', 'months' => 6], $months)->assertCreated();
        $this->sanction($origin, ['duration_type' => 'months', 'months' => 1], $months)->assertCreated();
        $this->sanction($origin, ['duration_type' => 'tournament'], $whole)->assertCreated();

        $this->finish();

        $this->assertSame(['expired:0'], $this->states($matches));
        $this->assertSame(['completed:0', 'expired:0'], $this->states($months));
        $this->assertSame(['completed:0'], $this->states($whole));
        $this->assertSame(0, Sanction::query()->whereNull('closed_at')->count());
    }

    public function test_a_walkover_that_closes_both_legs_counts_two_matches(): void
    {
        $this->world();
        $origin = $this->playedWith('2026-11-01 10:00:00');
        $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 3])->assertCreated();
        [$first] = $this->playoffTie(2);

        $this->postJson($this->url("/matches/{$first->id}/walkover"), ['loser_registration_id' => $this->away->id], $this->header)
            ->assertOk()->assertJsonPath('tie.winner_registration_id', $this->home->id);
        $this->assertSame(['active:2'], $this->states());

        $this->clear($first);
        $this->assertSame(['active:0'], $this->states());
    }

    public function test_a_suspension_of_the_last_matchday_is_served_in_the_playoffs(): void
    {
        $this->world();
        $this->playedWith('2026-11-01 10:00:00', 'red_card');
        [$semifinal] = $this->playoffTie(1);
        $this->assertSame('suspended', $this->eligibility($semifinal));
        $this->play($semifinal);

        $this->assertSame(['completed:1'], $this->states());
    }

    public function test_the_referee_compares_months_with_the_match_date(): void
    {
        $this->world();
        $origin = $this->playedWith('2026-11-01 10:00:00');
        $this->sanction($origin, ['duration_type' => 'months', 'months' => 1])->assertCreated()->assertJsonPath('ends_on', '2026-12-01');
        $during = $this->match('2026-12-01 20:00:00');
        $after = $this->match('2026-12-02 20:00:00');

        $this->assertSame('suspended', $this->eligibility($during));
        $this->assertSame('eligible', $this->eligibility($after));

        // Con otra en espera, para esa fecha ya le tocaría la siguiente.
        $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 1])->assertCreated();
        $this->assertSame('suspended', $this->eligibility($after));
    }

    public function test_the_manager_sees_what_is_left(): void
    {
        $this->world();
        $origin = $this->playedWith('2026-11-01 10:00:00', 'red_card');
        $id = $this->sanction($origin, ['duration_type' => 'matches', 'matches' => 3])->assertCreated()->json('id');
        $this->playedWith('2026-11-08 10:00:00');
        $this->playedWith('2026-11-15 10:00:00');

        $this->assertSame(['type' => 'matches', 'matches_left' => 2, 'ends_on' => null], $this->summaryOfPlayer()['suspension']);
        $this->assertSame(2, $this->summaryOfPlayer()['suspension_matches_left']);

        $this->app['auth']->forgetGuards();
        $this->edit($id, ['duration_type' => 'tournament'])->assertOk();
        $this->assertSame('suspended', $this->summaryOfPlayer()['eligibility']);
        $this->assertNull($this->summaryOfPlayer()['suspension_matches_left']);
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryOfPlayer(): array
    {
        $manager = $this->home->team?->manager;
        assert($manager !== null);
        $players = collect($this->getJson("/api/manager/registrations/{$this->home->id}/summary", $this->headerFor($manager))->assertOk()->json('players'));

        return $players->firstWhere('player_id', $this->player->id);
    }
}
