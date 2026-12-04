<?php

namespace Tests\Feature\Plans;

use App\Core\Enum\Message;
use App\Core\Enum\TournamentStatus;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\Plan;
use App\Models\Tournament;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Leagues\InteractsWithLeagues;
use Tests\TestCase;

class ManagePlansTest extends TestCase
{
    use InteractsWithLeagues, RefreshDatabase;

    /** @var array<string, string> */
    private array $header;

    protected function setUp(): void
    {
        parent::setUp();

        $this->header = $this->authHeader($this->actingAsSuperadmin()[1]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge(['name' => 'Básico', 'max_teams' => 8, 'monthly_price' => 249.5], $overrides);
    }

    public function test_only_the_superadmin_can_use_the_catalog(): void
    {
        $plan = Plan::factory()->create();
        $header = $this->authHeader($this->createLeagueAdmin()->createToken('t')->plainTextToken);
        $requests = [
            ['getJson', '/api/plans'], ['getJson', "/api/plans/{$plan->id}"], ['postJson', '/api/plans'],
            ['putJson', "/api/plans/{$plan->id}"], ['patchJson', "/api/plans/{$plan->id}/status"],
            ['postJson', "/api/plans/{$plan->id}/duplicate"],
        ];

        foreach ($requests as [$method, $url]) {
            $method === 'getJson'
                ? $this->getJson($url, $header)->assertForbidden()
                : $this->{$method}($url, $this->payload(), $header)->assertForbidden();
        }
        $this->assertDatabaseCount('plans', 1);
    }

    public function test_creates_an_active_plan(): void
    {
        $this->postJson('/api/plans', $this->payload(['is_active' => false]), $this->header)
            ->assertCreated()
            ->assertJsonPath('name', 'Básico')
            ->assertJsonPath('max_teams', 8)
            ->assertJsonPath('monthly_price', 249.5)
            ->assertJsonPath('is_active', true)
            ->assertJsonPath('in_use', false);

        $this->postJson('/api/plans', $this->payload(['name' => 'Gratis', 'monthly_price' => 0]), $this->header)->assertCreated();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'sin nombre' => [['name' => null], 'name'],
            'nombre largo' => [['name' => str_repeat('a', 101)], 'name'],
            'tope menor que 2' => [['max_teams' => 1], 'max_teams'],
            'tope enorme' => [['max_teams' => 65536], 'max_teams'],
            'precio negativo' => [['monthly_price' => -1], 'monthly_price'],
            'tres decimales' => [['monthly_price' => 1.999], 'monthly_price'],
            'precio enorme' => [['monthly_price' => 100000000], 'monthly_price'],
        ];
    }

    /**
     * @dataProvider invalidPayloads
     *
     * @param  array<string, mixed>  $override
     */
    public function test_rejects_invalid_payloads(array $override, string $field): void
    {
        $this->postJson('/api/plans', $this->payload($override), $this->header)
            ->assertUnprocessable()->assertJsonStructure(['error' => [$field]]);
        $this->assertDatabaseCount('plans', 0);
    }

    public function test_rejects_a_repeated_name(): void
    {
        Plan::factory()->create(['name' => 'Básico']);

        $this->postJson('/api/plans', $this->payload(['name' => ' BASICO ']), $this->header)
            ->assertUnprocessable()->assertJsonPath('error.name.0', Message::PLAN_NAME_TAKEN);
    }

    public function test_lists_filtered_and_ordered_by_teams_and_name(): void
    {
        Plan::factory()->create(['name' => 'Zeta', 'max_teams' => 8]);
        Plan::factory()->create(['name' => 'Grande', 'max_teams' => 32]);
        Plan::factory()->create(['name' => 'Alfa', 'max_teams' => 8])->forceFill(['is_active' => false])->save();

        $this->getJson('/api/plans', $this->header)->assertOk()
            ->assertJsonPath('data.0.name', 'Alfa')->assertJsonPath('data.1.name', 'Zeta')->assertJsonPath('data.2.name', 'Grande');
        $this->getJson('/api/plans?search=ran', $this->header)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/plans?is_active=false', $this->header)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Alfa');
        $this->getJson('/api/plans?is_active=true', $this->header)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_edits_every_field_of_a_plan_that_is_not_in_use(): void
    {
        $plan = Plan::factory()->create(['name' => 'Básico']);

        $this->putJson("/api/plans/{$plan->id}", ['name' => 'Básico'], $this->header)->assertOk()->assertJsonPath('max_teams', 16);
        $this->putJson("/api/plans/{$plan->id}", $this->payload(['name' => 'Nuevo', 'max_teams' => 20, 'monthly_price' => 500]), $this->header)
            ->assertOk()->assertJsonPath('name', 'Nuevo')->assertJsonPath('max_teams', 20)->assertJsonPath('monthly_price', 500);
        $this->getJson("/api/plans/{$plan->id}", $this->header)->assertOk()->assertJsonPath('name', 'Nuevo');
    }

    public function test_a_plan_in_use_only_changes_its_name(): void
    {
        $plan = Plan::factory()->create(['max_teams' => 16, 'monthly_price' => 399]);
        // Hasta la fase 2 nada pone un plan en uso: se simula en el binding de la ruta.
        Route::bind('plan', fn (string $id) => PlanInUse::query()->findOrFail($id));
        $url = "/api/plans/{$plan->id}";

        foreach ([['max_teams' => 24], ['monthly_price' => 400]] as $change) {
            $this->putJson($url, ['name' => 'Otro'] + $change, $this->header)
                ->assertUnprocessable()->assertJsonPath('error', Message::PLAN_IN_USE_LOCKED);
        }

        $this->putJson($url, ['name' => 'Renombrado', 'max_teams' => 16, 'monthly_price' => 399.00], $this->header)
            ->assertOk()->assertJsonPath('name', 'Renombrado')->assertJsonPath('in_use', true);
    }

    private function tournamentWith(Plan $plan, TournamentStatus $status): void
    {
        Tournament::factory()->status($status)->create()->forceFill(['plan_id' => $plan->id])->save();
    }

    public function test_counts_distinct_leagues_and_activated_tournaments(): void
    {
        $plan = Plan::factory()->create(['name' => 'Alfa', 'max_teams' => 8]);
        Plan::factory()->create(['name' => 'Beta', 'max_teams' => 16]);
        $league = League::factory()->create();
        // Dos asignaciones iguales en la misma liga cuentan una vez.
        $twice = LeaguePlan::factory()->count(2)->create(['league_id' => $league->id, 'plan_id' => $plan->id]);
        $other = LeaguePlan::factory()->create(['plan_id' => $plan->id]);

        foreach ([TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS, TournamentStatus::FINISHED] as $status) {
            $this->tournamentWith($plan, $status);
        }
        Tournament::factory()->create();

        $this->getJson('/api/plans', $this->header)->assertOk()
            ->assertJsonPath('data.0.leagues_count', 2)->assertJsonPath('data.0.tournaments_count', 3)
            ->assertJsonPath('data.1.leagues_count', 0)->assertJsonPath('data.1.tournaments_count', 0)
            ->assertJsonPath('data.1.in_use', false);
        $this->getJson("/api/plans/{$plan->id}", $this->header)->assertOk()
            ->assertJsonPath('leagues_count', 2)->assertJsonPath('tournaments_count', 3)->assertJsonPath('in_use', true);

        $twice->push($other)->each(fn (LeaguePlan $leaguePlan) => $leaguePlan->delete());

        $this->getJson('/api/plans', $this->header)->assertOk()
            ->assertJsonPath('data.0.leagues_count', 0)->assertJsonPath('data.0.tournaments_count', 3)
            ->assertJsonPath('data.0.in_use', true);
    }

    public function test_a_plan_a_tournament_used_stays_locked_without_leagues(): void
    {
        $plan = Plan::factory()->create(['max_teams' => 16, 'monthly_price' => 399]);
        $url = "/api/plans/{$plan->id}";
        $this->getJson($url, $this->header)->assertOk()->assertJsonPath('in_use', false);
        $this->tournamentWith($plan, TournamentStatus::FINISHED);

        foreach ([['max_teams' => 24], ['monthly_price' => 400]] as $change) {
            $this->putJson($url, ['name' => 'Otro'] + $change, $this->header)
                ->assertUnprocessable()->assertJsonPath('error', Message::PLAN_IN_USE_LOCKED);
        }

        $this->putJson($url, ['name' => 'Renombrado'], $this->header)->assertOk()
            ->assertJsonPath('name', 'Renombrado')->assertJsonPath('in_use', true)
            ->assertJsonPath('leagues_count', 0)->assertJsonPath('tournaments_count', 1);
    }

    public function test_the_list_does_not_query_per_plan(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/plans', $this->header)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        Plan::factory()->create();
        // La primera petición carga el usuario; las siguientes lo reutilizan.
        $queries();
        $withOne = $queries();
        Plan::factory()->count(4)->create();

        $this->assertSame($withOne, $queries());
    }

    public function test_activates_and_deactivates_idempotently(): void
    {
        $plan = Plan::factory()->create();

        foreach ([false, false, true, true] as $isActive) {
            $this->patchJson("/api/plans/{$plan->id}/status", ['is_active' => $isActive], $this->header)
                ->assertOk()->assertJsonPath('is_active', $isActive);
        }
    }

    public function test_duplicates_numbering_the_copies(): void
    {
        $plan = Plan::factory()->create(['name' => 'Básico', 'max_teams' => 12, 'monthly_price' => 329]);
        $plan->forceFill(['is_active' => false])->save();
        $url = "/api/plans/{$plan->id}/duplicate";

        foreach (['Básico (copia)', 'Básico (copia 2)', 'Básico (copia 3)'] as $name) {
            $this->postJson($url, [], $this->header)->assertCreated()
                ->assertJsonPath('name', $name)->assertJsonPath('max_teams', 12)
                ->assertJsonPath('monthly_price', 329)->assertJsonPath('is_active', true);
        }

        $this->postJson($url, ['name' => 'Premium'], $this->header)->assertCreated()->assertJsonPath('name', 'Premium');
        $this->postJson($url, ['name' => 'premium'], $this->header)->assertUnprocessable()->assertJsonPath('error.name.0', Message::PLAN_NAME_TAKEN);
    }

    public function test_a_copy_of_a_long_name_fits_the_column(): void
    {
        $plan = Plan::factory()->create(['name' => str_repeat('a', 100)]);

        $name = $this->postJson("/api/plans/{$plan->id}/duplicate", [], $this->header)->assertCreated()->json('name');

        $this->assertSame(str_repeat('a', 92).' (copia)', $name);
    }

    public function test_the_seeder_neither_duplicates_nor_modifies(): void
    {
        $this->seed(PlansSeeder::class);
        $this->assertDatabaseCount('plans', 9);
        Plan::query()->where('name', 'Hasta 8 equipos')->update(['monthly_price' => 1, 'is_active' => false]);

        $this->seed(PlansSeeder::class);

        $this->assertDatabaseCount('plans', 9);
        $this->assertDatabaseHas('plans', ['name' => 'Hasta 8 equipos', 'monthly_price' => 1, 'is_active' => false]);
        $this->assertDatabaseHas('plans', ['name' => 'Hasta 64 equipos', 'max_teams' => 64, 'monthly_price' => 999]);
    }
}
