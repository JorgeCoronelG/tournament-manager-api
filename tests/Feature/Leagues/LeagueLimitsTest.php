<?php

namespace Tests\Feature\Leagues;

use App\Core\Enum\Role as RoleEnum;
use App\Core\Enum\TournamentStatus;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\Registration;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeagueLimitsTest extends TestCase
{
    use InteractsWithLeagues, RefreshDatabase;

    /**
     * @return array{0: League, 1: array<string, string>}
     */
    private function league(): array
    {
        $admin = $this->createLeagueAdmin();
        $league = League::factory()->create(['admin_user_id' => $admin->id]);

        return [$league, $this->authHeader($admin->createToken('t')->plainTextToken)];
    }

    /**
     * @return array<string, string>
     */
    private function superadmin(): array
    {
        [, $token] = $this->actingAsSuperadmin();

        return $this->authHeader($token);
    }

    private function tournament(League $league, TournamentStatus $status = TournamentStatus::PLANNING, int $registrations = 2): Tournament
    {
        $tournament = Tournament::factory()->status($status)->create(['league_id' => $league->id]);

        for ($i = 0; $i < $registrations; $i++) {
            Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => Team::factory()->create(['league_id' => $league->id])->id]);
        }

        return $tournament;
    }

    public function test_the_old_limits_are_ignored_and_no_longer_returned(): void
    {
        $header = $this->superadmin();
        $admin = $this->createLeagueAdmin();
        $body = ['name' => 'Liga', 'admin_user_id' => $admin->id, 'max_active_tournaments' => 0, 'max_teams_per_tournament' => 'x'];

        $id = $this->postJson('/api/leagues', $body, $header)->assertCreated()
            ->assertJsonMissingPath('max_active_tournaments')->assertJsonMissingPath('max_teams_per_tournament')->json('id');
        $this->putJson("/api/leagues/{$id}", $body, $header)->assertOk();
        $this->assertDatabaseHas('leagues', ['id' => $id, 'max_active_tournaments' => null, 'max_teams_per_tournament' => null]);
    }

    public function test_limits_endpoint_reports_plans_totals_and_usage(): void
    {
        [$league, $header] = $this->league();
        $first = LeaguePlan::factory()->create(['league_id' => $league->id, 'quantity' => 3, 'max_teams' => 8, 'monthly_price' => 249]);
        $second = LeaguePlan::factory()->create(['league_id' => $league->id, 'quantity' => 1, 'max_teams' => 16, 'monthly_price' => 399]);
        $running = $this->tournament($league, TournamentStatus::IN_PROGRESS, 3);
        $running->forceFill(['league_plan_id' => $first->id])->save();
        $this->tournament($league, TournamentStatus::FINISHED, 2);
        $planning = $this->tournament($league, TournamentStatus::PLANNING, 1);
        Registration::factory()->withdrawn()->create(['tournament_id' => $planning->id]);
        $this->tournament(League::factory()->create(), TournamentStatus::IN_PROGRESS, 4);

        $row = fn (LeaguePlan $plan, int $occupied) => [
            'id' => $plan->id, 'plan_name' => $plan->plan_name, 'max_teams' => $plan->max_teams, 'monthly_price' => (int) $plan->monthly_price,
            'quantity' => $plan->quantity, 'occupied' => $occupied, 'available' => $plan->quantity - $occupied,
        ];

        $this->getJson("/api/leagues/{$league->id}/limits", $header)->assertOk()->assertExactJson([
            'plans' => [$row($first, 1), $row($second, 0)],
            'totals' => ['quantity_total' => 4, 'occupied_total' => 1, 'available_total' => 3],
            'usage' => [
                'active_tournaments' => 1,
                'tournaments' => [
                    ['id' => $running->id, 'name' => $running->name, 'status' => 'in_progress', 'active_registrations' => 3],
                    ['id' => $planning->id, 'name' => $planning->name, 'status' => 'planning', 'active_registrations' => 1],
                ],
            ],
        ]);
    }

    public function test_limits_endpoint_access(): void
    {
        [$league, $header] = $this->league();
        [$other] = $this->league();

        $this->getJson("/api/leagues/{$other->id}/limits", $header)->assertForbidden();
        $this->getJson("/api/leagues/{$league->id}/limits", $this->superadmin())->assertOk();

        // El guard conserva al usuario de la petición anterior dentro de la misma prueba.
        $this->app['auth']->forgetGuards();
        $referee = User::factory()->create();
        $referee->roles()->attach($this->createRole(RoleEnum::REFEREE));
        $this->getJson("/api/leagues/{$league->id}/limits", $this->authHeader($referee->createToken('t')->plainTextToken))->assertForbidden();
    }
}
