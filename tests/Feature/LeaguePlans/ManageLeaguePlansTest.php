<?php

namespace Tests\Feature\LeaguePlans;

use App\Core\Enum\Message;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Leagues\InteractsWithLeagues;
use Tests\TestCase;

class ManageLeaguePlansTest extends TestCase
{
    use InteractsWithLeagues, RefreshDatabase;

    /** @var array<string, string> */
    private array $header;

    private int $superadminId;

    private League $league;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        [$superadmin, $token] = $this->actingAsSuperadmin();
        $this->superadminId = $superadmin->id;
        $this->header = $this->authHeader($token);
        $this->league = League::factory()->create();
        $this->url = "/api/leagues/{$this->league->id}/plans";
    }

    private function leaguePlan(array $attributes = []): LeaguePlan
    {
        return LeaguePlan::factory()->create(['league_id' => $this->league->id] + $attributes);
    }

    private function simulateOccupied(): void
    {
        // Hasta la fase 3 ningún torneo ocupa un plan de la liga: se simula en el binding de la ruta.
        Route::bind('leaguePlan', fn (string $id) => OccupiedLeaguePlan::query()->findOrFail($id));
    }

    public function test_a_league_admin_cannot_manage_league_plans_not_even_in_their_league(): void
    {
        $admin = $this->createLeagueAdmin();
        $this->league->update(['admin_user_id' => $admin->id]);
        $leaguePlan = $this->leaguePlan();
        $header = $this->authHeader($admin->createToken('t')->plainTextToken);
        $payload = ['plan_id' => $leaguePlan->plan_id, 'quantity' => 3];

        $this->getJson($this->url, $header)->assertForbidden();
        $this->postJson($this->url, $payload, $header)->assertForbidden();
        $this->putJson("{$this->url}/{$leaguePlan->id}", $payload, $header)->assertForbidden();
        $this->deleteJson("{$this->url}/{$leaguePlan->id}", [], $header)->assertForbidden();
        $this->assertDatabaseCount('league_plans', 1);
    }

    public function test_assigning_copies_the_plan_terms(): void
    {
        $plan = Plan::factory()->create(['name' => 'Básico', 'max_teams' => 8, 'monthly_price' => 249.5]);

        foreach ([2, 1] as $quantity) {
            $this->postJson($this->url, ['plan_id' => $plan->id, 'quantity' => $quantity], $this->header)
                ->assertCreated()
                ->assertJsonPath('league_id', $this->league->id)
                ->assertJsonPath('plan_name', 'Básico')
                ->assertJsonPath('max_teams', 8)
                ->assertJsonPath('monthly_price', 249.5)
                ->assertJsonPath('quantity', $quantity)
                ->assertJsonPath('occupied', 0)
                ->assertJsonPath('available', $quantity);
        }

        $this->assertDatabaseHas('league_plans', ['plan_id' => $plan->id, 'created_by' => $this->superadminId]);
        $this->getJson($this->url, $this->header)->assertOk()->assertJsonCount(2);
    }

    public function test_rejects_an_inactive_plan_and_invalid_data(): void
    {
        $plan = Plan::factory()->create();
        $plan->forceFill(['is_active' => false])->save();

        $this->postJson($this->url, ['plan_id' => $plan->id, 'quantity' => 1], $this->header)
            ->assertUnprocessable()->assertJsonPath('error', Message::PLAN_INACTIVE_NOT_ASSIGNABLE);

        foreach ([0, 65536] as $quantity) {
            $this->postJson($this->url, ['plan_id' => $plan->id, 'quantity' => $quantity], $this->header)
                ->assertUnprocessable()->assertJsonStructure(['error' => ['quantity']]);
        }

        $this->postJson($this->url, ['plan_id' => 999999, 'quantity' => 1], $this->header)
            ->assertUnprocessable()->assertJsonStructure(['error' => ['plan_id']]);
        $this->assertDatabaseCount('league_plans', 0);
    }

    public function test_later_plan_changes_do_not_touch_the_league_plan(): void
    {
        $plan = Plan::factory()->create(['name' => 'Básico', 'max_teams' => 8, 'monthly_price' => 249]);
        $id = $this->postJson($this->url, ['plan_id' => $plan->id, 'quantity' => 1], $this->header)->json('id');
        $plan->forceFill(['name' => 'Otro', 'max_teams' => 32, 'monthly_price' => 999, 'is_active' => false])->save();

        $this->putJson("{$this->url}/{$id}", ['quantity' => 4, 'monthly_price' => 1], $this->header)
            ->assertOk()
            ->assertJsonPath('quantity', 4)
            ->assertJsonPath('plan_name', 'Básico')
            ->assertJsonPath('max_teams', 8)
            ->assertJsonPath('monthly_price', 249);
    }

    public function test_an_inactive_league_keeps_its_plans_manageable(): void
    {
        $this->league->update(['status' => 'inactive']);
        $leaguePlan = $this->leaguePlan();

        $this->getJson($this->url, $this->header)->assertOk()->assertJsonCount(1);
        $this->putJson("{$this->url}/{$leaguePlan->id}", ['quantity' => 2], $this->header)->assertOk();
    }

    public function test_an_occupied_league_plan_limits_quantity_and_cannot_be_removed(): void
    {
        $leaguePlan = $this->leaguePlan(['quantity' => 3]);
        $this->simulateOccupied();
        $url = "{$this->url}/{$leaguePlan->id}";

        $this->putJson($url, ['quantity' => 1], $this->header)
            ->assertUnprocessable()->assertJsonPath('error', Message::LEAGUE_PLAN_QUANTITY_BELOW_OCCUPIED);
        $this->putJson($url, ['quantity' => 2], $this->header)
            ->assertOk()->assertJsonPath('occupied', 2)->assertJsonPath('available', 0);
        $this->deleteJson($url, [], $this->header)
            ->assertUnprocessable()->assertJsonPath('error', Message::LEAGUE_PLAN_IN_USE);
        $this->assertDatabaseCount('league_plans', 1);
    }

    public function test_removes_a_free_league_plan_for_good(): void
    {
        $leaguePlan = $this->leaguePlan();

        $this->deleteJson("{$this->url}/{$leaguePlan->id}", [], $this->header)->assertNoContent();

        $this->assertDatabaseCount('league_plans', 0);
    }

    public function test_a_league_plan_of_another_league_is_not_found(): void
    {
        $leaguePlan = LeaguePlan::factory()->create();

        $this->putJson("{$this->url}/{$leaguePlan->id}", ['quantity' => 5], $this->header)->assertNotFound();
        $this->deleteJson("{$this->url}/{$leaguePlan->id}", [], $this->header)->assertNotFound();
        $this->assertDatabaseHas('league_plans', ['id' => $leaguePlan->id, 'quantity' => 1]);
    }

    public function test_a_plan_assigned_to_a_league_locks_its_terms(): void
    {
        $plan = Plan::factory()->create(['max_teams' => 16, 'monthly_price' => 399]);
        $this->assertFalse($plan->isInUse());
        $this->leaguePlan(['plan_id' => $plan->id]);

        $this->assertTrue($plan->isInUse());

        foreach ([['max_teams' => 24], ['monthly_price' => 400]] as $change) {
            $this->putJson("/api/plans/{$plan->id}", ['name' => $plan->name] + $change, $this->header)
                ->assertUnprocessable()->assertJsonPath('error', Message::PLAN_IN_USE_LOCKED);
        }

        $this->getJson('/api/plans', $this->header)->assertOk()->assertJsonPath('data.0.in_use', true);
    }

    public function test_plans_of_a_deleted_league_are_kept_but_do_not_lock_the_plan(): void
    {
        $plan = Plan::factory()->create(['max_teams' => 16]);
        $leaguePlan = $this->leaguePlan(['plan_id' => $plan->id]);

        $this->deleteJson("/api/leagues/{$this->league->id}", [], $this->header)->assertSuccessful();

        $this->assertDatabaseHas('league_plans', ['id' => $leaguePlan->id]);
        $this->getJson('/api/plans', $this->header)->assertOk()->assertJsonPath('data.0.in_use', false);
        $this->putJson("/api/plans/{$plan->id}", ['name' => $plan->name, 'max_teams' => 24], $this->header)
            ->assertOk()->assertJsonPath('in_use', false);
        $this->assertDatabaseHas('league_plans', ['id' => $leaguePlan->id, 'max_teams' => 16]);
    }
}
