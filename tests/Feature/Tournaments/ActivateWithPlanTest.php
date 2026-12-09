<?php

namespace Tests\Feature\Tournaments;

use App\Contracts\Repositories\TournamentRepositoryInterface;
use App\Core\Enum\Message;
use App\Core\Enum\TeamStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\Registration;
use App\Models\Team;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\RacingTournamentRepository;
use Tests\TestCase;

class ActivateWithPlanTest extends TestCase
{
    use InteractsWithTournaments, RefreshDatabase;

    private League $league;

    /** @var array<string, string> */
    private array $header;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->league, $this->header] = $this->leagueWithAdminHeader();
    }

    protected function tearDown(): void
    {
        RacingTournamentRepository::$beforeLock = null;

        parent::tearDown();
    }

    private function leaguePlan(array $attributes = []): LeaguePlan
    {
        return LeaguePlan::factory()->create($attributes + ['league_id' => $this->league->id]);
    }

    private function tournament(int $teams = 2, TournamentStatus $status = TournamentStatus::PLANNING): Tournament
    {
        $tournament = Tournament::factory()->create(['league_id' => $this->league->id]);
        $groupId = $tournament->groups()->value('id');

        for ($i = 0; $i < $teams; $i++) {
            $team = Team::factory()->create(['league_id' => $this->league->id]);
            Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => $team->id, 'group_id' => $groupId]);
        }

        $tournament->forceFill(['status' => $status])->save();

        return $tournament;
    }

    private function changeStatus(Tournament $tournament, array $body): TestResponse
    {
        return $this->patchJson("/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/status", $body, $this->header);
    }

    private function activate(Tournament $tournament, ?LeaguePlan $leaguePlan): TestResponse
    {
        return $this->changeStatus($tournament, ['status' => 'in_progress', 'league_plan_id' => $leaguePlan?->id]);
    }

    private function assertRejected(TestResponse $response, Tournament $tournament, string $message): void
    {
        $response->assertUnprocessable()->assertJsonPath('error', $message);
        $this->assertDatabaseHas('tournaments', ['id' => $tournament->id, 'status' => 'planning', 'league_plan_id' => null, 'plan_name' => null]);
    }

    public function test_activating_saves_the_catalog_plan_without_exposing_it(): void
    {
        $leaguePlan = $this->leaguePlan();
        $tournament = $this->tournament();

        $this->activate($tournament, $leaguePlan)->assertOk()->assertJsonMissingPath('plan_id');

        $this->assertSame($leaguePlan->plan_id, $tournament->fresh()->plan_id);
    }

    public function test_activating_saves_the_plan_and_a_copy_of_its_terms(): void
    {
        $leaguePlan = $this->leaguePlan(['plan_name' => 'Básico', 'max_teams' => 8, 'monthly_price' => 249.5]);
        $tournament = $this->tournament();

        $this->activate($tournament, $leaguePlan)->assertOk()->assertJsonPath('status', 'in_progress');

        $this->assertDatabaseHas('tournaments', [
            'id' => $tournament->id, 'league_plan_id' => $leaguePlan->id, 'plan_name' => 'Básico', 'max_teams' => 8, 'monthly_price' => 249.5,
        ]);
    }

    public function test_rejects_each_invalid_choice(): void
    {
        $tournament = $this->tournament(3);

        $this->assertRejected($this->activate($tournament, null), $tournament, Message::TOURNAMENT_LEAGUE_WITHOUT_PLANS);

        $small = $this->leaguePlan(['max_teams' => 2]);

        $this->assertRejected($this->activate($tournament, null), $tournament, Message::TOURNAMENT_PLAN_REQUIRED);
        $this->assertRejected($this->activate($tournament, LeaguePlan::factory()->create()), $tournament, Message::TOURNAMENT_PLAN_NOT_IN_LEAGUE);
        $this->assertRejected($this->activate($tournament, $small), $tournament, Message::getMessagePlanTeamsExceeded(3, 2));
    }

    public function test_banned_teams_do_not_count_against_the_plan_limit(): void
    {
        $tournament = $this->tournament(3);
        Team::query()->where('league_id', $this->league->id)->firstOrFail()->forceFill(['status' => TeamStatus::BANNED])->save();

        $this->activate($tournament, $this->leaguePlan(['max_teams' => 2]))->assertOk();
    }

    public function test_a_finished_tournament_frees_its_place(): void
    {
        $leaguePlan = $this->leaguePlan(['quantity' => 1]);
        $first = $this->tournament();
        $second = $this->tournament();
        $this->activate($first, $leaguePlan)->assertOk();

        $this->assertRejected($this->activate($second, $leaguePlan), $second, Message::TOURNAMENT_PLAN_FULL);
        $first->refresh()->forceFill(['status' => TournamentStatus::PLAYOFFS])->save();
        $this->assertRejected($this->activate($second, $leaguePlan), $second, Message::TOURNAMENT_PLAN_FULL);

        // Finalizar ignora league_plan_id.
        $this->changeStatus($first, ['status' => 'finished', 'league_plan_id' => 'x'])->assertOk();
        $this->assertSame(0, $leaguePlan->occupied());
        $this->activate($second, $leaguePlan)->assertOk();
    }

    public function test_only_one_of_two_simultaneous_activations_takes_the_last_place(): void
    {
        $leaguePlan = $this->leaguePlan(['quantity' => 1]);
        $winner = $this->tournament();
        $loser = $this->tournament();
        $this->app->bind(TournamentRepositoryInterface::class, RacingTournamentRepository::class);
        RacingTournamentRepository::$beforeLock = fn () => $winner->forceFill([
            'status' => TournamentStatus::IN_PROGRESS, 'league_plan_id' => $leaguePlan->id,
        ])->save();

        $this->assertRejected($this->activate($loser, $leaguePlan), $loser, Message::TOURNAMENT_PLAN_FULL);
    }

    public function test_the_team_limit_applies_to_a_running_tournament_and_a_replacement_is_allowed(): void
    {
        $tournament = $this->tournament(2);
        $this->activate($tournament, $this->leaguePlan(['max_teams' => 2]))->assertOk();
        $url = "/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/registrations";
        $team = Team::factory()->create(['league_id' => $this->league->id]);

        $this->postJson($url, ['team_ids' => [$team->id]], $this->header)
            ->assertUnprocessable()->assertJsonPath('error', Message::getMessageTournamentTeamLimit(2));

        $registration = $tournament->registrations()->firstOrFail();
        $this->postJson("{$url}/{$registration->id}/replace", ['team_id' => $team->id, 'reason' => 'Se retiró'], $this->header)->assertOk();
    }

    public function test_planning_has_no_team_limit(): void
    {
        $this->leaguePlan(['max_teams' => 2]);
        $tournament = $this->tournament(2);
        $ids = Team::factory()->count(3)->create(['league_id' => $this->league->id])->pluck('id')->all();

        $this->postJson("/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/registrations", ['team_ids' => $ids], $this->header)->assertCreated();
    }

    public function test_a_running_tournament_without_a_plan_keeps_working(): void
    {
        $leaguePlan = $this->leaguePlan(['quantity' => 1]);
        $old = $this->tournament(2, TournamentStatus::IN_PROGRESS);
        $team = Team::factory()->create(['league_id' => $this->league->id]);
        $url = "/api/leagues/{$this->league->id}/tournaments/{$old->id}";

        $this->assertSame(0, $leaguePlan->occupied());
        $this->getJson($url, $this->header)->assertOk();
        $this->postJson("{$url}/registrations", ['team_ids' => [$team->id]], $this->header)
            ->assertUnprocessable()->assertJsonPath('error', Message::REGISTRATION_TOURNAMENT_NOT_PLANNING);
        $this->activate($this->tournament(), $leaguePlan)->assertOk();
        $this->changeStatus($old, ['status' => 'finished'])->assertOk();
    }

    /**
     * Comprueba los cuatro campos en el detalle y en la lista.
     *
     * @param  array<string, mixed>  $expected
     */
    private function assertPlanFields(Tournament $tournament, array $expected): void
    {
        $url = "/api/leagues/{$this->league->id}/tournaments";
        $detail = $this->getJson("{$url}/{$tournament->id}", $this->header)->assertOk()->json();
        $row = collect($this->getJson($url, $this->header)->assertOk()->json('data'))->firstWhere('id', $tournament->id);

        foreach ([$detail, $row] as $body) {
            foreach ($expected as $key => $value) {
                $this->assertArrayHasKey($key, $body);
                $this->assertSame($value, $body[$key], $key);
            }
        }
    }

    public function test_responses_show_the_saved_copy_even_after_the_league_plan_is_removed(): void
    {
        $empty = ['league_plan_id' => null, 'plan_name' => null, 'max_teams' => null, 'monthly_price' => null];
        $leaguePlan = $this->leaguePlan(['plan_name' => 'Básico', 'max_teams' => 8, 'monthly_price' => 249.5]);
        $tournament = $this->tournament();
        $this->assertPlanFields($tournament, $empty);

        $saved = ['plan_name' => 'Básico', 'max_teams' => 8, 'monthly_price' => 249.5];
        $this->activate($tournament, $leaguePlan)->assertOk()
            ->assertJsonPath('league_plan_id', $leaguePlan->id)->assertJsonPath('plan_name', 'Básico')
            ->assertJsonPath('max_teams', 8)->assertJsonPath('monthly_price', 249.5);
        $this->assertPlanFields($tournament, ['league_plan_id' => $leaguePlan->id] + $saved);

        $this->changeStatus($tournament, ['status' => 'finished'])->assertOk()->assertJsonPath('plan_name', 'Básico');
        $leaguePlan->delete();
        $this->assertPlanFields($tournament, ['league_plan_id' => null] + $saved);

        $this->assertPlanFields($this->tournament(2, TournamentStatus::IN_PROGRESS), $empty);
    }
}
