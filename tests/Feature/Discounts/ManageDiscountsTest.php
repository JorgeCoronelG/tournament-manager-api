<?php

namespace Tests\Feature\Discounts;

use App\Core\Enum\Message;
use App\Core\Enum\TournamentStatus;
use App\Models\Discount;
use App\Models\LeaguePlan;
use App\Models\Tournament;
use Database\Seeders\DevelopmentSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Leagues\InteractsWithLeagues;
use Tests\TestCase;

class ManageDiscountsTest extends TestCase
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
        return array_merge(['name' => 'Bienvenida', 'percentage' => 12.5, 'duration_type' => 'months', 'duration_months' => 3], $overrides);
    }

    public function test_only_the_superadmin_can_use_the_catalog(): void
    {
        $discount = Discount::factory()->create();
        $header = $this->authHeader($this->createLeagueAdmin()->createToken('t')->plainTextToken);
        $url = "/api/discounts/{$discount->id}";

        $this->getJson('/api/discounts', $header)->assertForbidden();
        $this->getJson($url, $header)->assertForbidden();
        $this->postJson('/api/discounts', $this->payload(), $header)->assertForbidden();
        $this->putJson($url, $this->payload(), $header)->assertForbidden();
        $this->patchJson("{$url}/status", ['is_active' => false], $header)->assertForbidden();
        $this->postJson("{$url}/duplicate", [], $header)->assertForbidden();
        $this->assertDatabaseCount('discounts', 1);
    }

    public function test_creates_an_active_discount_of_each_duration(): void
    {
        $this->postJson('/api/discounts', $this->payload(['is_active' => false]), $this->header)
            ->assertCreated()
            ->assertJsonPath('name', 'Bienvenida')
            ->assertJsonPath('percentage', 12.5)
            ->assertJsonPath('duration_type', 'months')
            ->assertJsonPath('duration_months', 3)
            ->assertJsonPath('is_active', true)
            ->assertJsonPath('in_use', false);

        $this->postJson('/api/discounts', ['name' => 'Total', 'percentage' => 100, 'duration_type' => 'whole_tournament'], $this->header)
            ->assertCreated()->assertJsonPath('duration_months', null);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'sin nombre' => [['name' => null], 'name'],
            'nombre largo' => [['name' => str_repeat('a', 101)], 'name'],
            'cero por ciento' => [['percentage' => 0], 'percentage'],
            'más de 100' => [['percentage' => 101], 'percentage'],
            'tres decimales' => [['percentage' => 1.999], 'percentage'],
            'sin duración' => [['duration_type' => null], 'duration_type'],
            'duración inválida' => [['duration_type' => 'years'], 'duration_type'],
            'meses sin cantidad' => [['duration_months' => null], 'duration_months'],
            'cero meses' => [['duration_months' => 0], 'duration_months'],
            'más de 60 meses' => [['duration_months' => 61], 'duration_months'],
            'meses decimales' => [['duration_months' => 1.5], 'duration_months'],
            'todo el torneo con meses' => [['duration_type' => 'whole_tournament'], 'duration_months'],
        ];
    }

    /**
     * @dataProvider invalidPayloads
     *
     * @param  array<string, mixed>  $override
     */
    public function test_rejects_invalid_payloads(array $override, string $field): void
    {
        $this->postJson('/api/discounts', $this->payload($override), $this->header)
            ->assertUnprocessable()->assertJsonStructure(['error' => [$field]]);
        $this->assertDatabaseCount('discounts', 0);
    }

    public function test_months_are_required_even_when_omitted(): void
    {
        $this->postJson('/api/discounts', ['name' => 'A', 'percentage' => 5, 'duration_type' => 'months'], $this->header)
            ->assertUnprocessable()->assertJsonStructure(['error' => ['duration_months']]);
    }

    public function test_rejects_a_repeated_name(): void
    {
        Discount::factory()->create(['name' => 'Bienvenida']);

        $this->postJson('/api/discounts', $this->payload(['name' => ' BIENVENIDA ']), $this->header)
            ->assertUnprocessable()->assertJsonPath('error.name.0', Message::DISCOUNT_NAME_TAKEN);
    }

    public function test_lists_filtered_and_ordered_by_name(): void
    {
        Discount::factory()->create(['name' => 'Zeta']);
        Discount::factory()->create(['name' => 'Alfa'])->forceFill(['is_active' => false])->save();

        $this->getJson('/api/discounts', $this->header)->assertOk()
            ->assertJsonPath('data.0.name', 'Alfa')->assertJsonPath('data.1.name', 'Zeta');
        $this->getJson('/api/discounts?search=et', $this->header)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/discounts?is_active=false', $this->header)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Alfa');
    }

    public function test_edits_a_discount_that_is_not_in_use(): void
    {
        $discount = Discount::factory()->create(['name' => 'Bienvenida', 'duration_months' => 2]);
        $url = "/api/discounts/{$discount->id}";

        $this->getJson($url, $this->header)->assertOk()->assertJsonPath('in_use', false)
            ->assertJsonPath('plans_count', 0)->assertJsonPath('tournaments_count', 0);
        $this->putJson($url, ['name' => 'Nuevo'], $this->header)->assertOk()
            ->assertJsonPath('name', 'Nuevo')->assertJsonPath('percentage', 50)->assertJsonPath('duration_months', 2);
        $this->putJson($url, ['name' => 'Nuevo', 'percentage' => 25, 'duration_type' => 'whole_tournament'], $this->header)->assertOk()
            ->assertJsonPath('percentage', 25)->assertJsonPath('duration_months', null);
        $this->putJson($url, ['name' => 'Nuevo', 'duration_months' => 4], $this->header)
            ->assertUnprocessable()->assertJsonPath('error.duration_months.0', Message::DISCOUNT_MONTHS_NOT_ALLOWED);
        $this->putJson($url, ['name' => 'Nuevo', 'duration_type' => 'months'], $this->header)
            ->assertUnprocessable()->assertJsonStructure(['error' => ['duration_months']]);
        $this->putJson($url, ['name' => 'Nuevo', 'duration_type' => 'months', 'duration_months' => 6], $this->header)
            ->assertOk()->assertJsonPath('duration_months', 6);
        $this->getJson($url, $this->header)->assertOk()->assertJsonPath('duration_type', 'months');
    }

    public function test_a_discount_in_use_only_changes_its_name(): void
    {
        $discount = Discount::factory()->create();
        $this->assertFalse($discount->isInUse());
        LeaguePlan::factory()->create()->forceFill(['discount_id' => $discount->id])->save();
        $this->assertTrue($discount->isInUse());
        $url = "/api/discounts/{$discount->id}";

        foreach ([['percentage' => 40], ['duration_months' => 2], ['duration_type' => 'whole_tournament']] as $change) {
            $this->putJson($url, ['name' => 'Otro'] + $change, $this->header)
                ->assertUnprocessable()->assertJsonPath('error', Message::DISCOUNT_IN_USE_LOCKED);
        }

        $this->putJson($url, ['name' => 'Renombrado', 'percentage' => 50, 'duration_type' => 'months', 'duration_months' => 1], $this->header)
            ->assertOk()->assertJsonPath('name', 'Renombrado')->assertJsonPath('in_use', true);
        $this->getJson('/api/discounts', $this->header)->assertOk()->assertJsonPath('data.0.in_use', true);
    }

    public function test_activates_and_deactivates(): void
    {
        $discount = Discount::factory()->create();

        foreach ([false, false, true] as $isActive) {
            $this->patchJson("/api/discounts/{$discount->id}/status", ['is_active' => $isActive], $this->header)
                ->assertOk()->assertJsonPath('is_active', $isActive);
        }
    }

    public function test_duplicates_numbering_the_copies(): void
    {
        $discount = Discount::factory()->create(['name' => 'Bienvenida', 'percentage' => 12.5, 'duration_months' => 3]);
        $discount->forceFill(['is_active' => false])->save();

        foreach (['Bienvenida (copia)', 'Bienvenida (copia 2)'] as $name) {
            $this->postJson("/api/discounts/{$discount->id}/duplicate", [], $this->header)->assertCreated()
                ->assertJsonPath('name', $name)->assertJsonPath('percentage', 12.5)
                ->assertJsonPath('duration_months', 3)->assertJsonPath('is_active', true);
        }
    }

    public function test_counts_the_tournaments_that_received_each_discount(): void
    {
        $discount = Discount::factory()->create(['name' => 'Alfa']);
        $unused = Discount::factory()->create(['name' => 'Beta']);

        foreach ([TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS, TournamentStatus::FINISHED] as $status) {
            Tournament::factory()->status($status)->create()->forceFill(['discount_id' => $discount->id])->save();
        }
        // Sin descuento: uno en planeación y otro en curso.
        Tournament::factory()->create();
        Tournament::factory()->status(TournamentStatus::IN_PROGRESS)->create();

        $this->getJson('/api/discounts', $this->header)->assertOk()
            ->assertJsonPath('data.0.tournaments_count', 3)
            ->assertJsonPath('data.1.tournaments_count', 0)
            // Sin planes asignados sigue en uso por los torneos que lo recibieron.
            ->assertJsonPath('data.0.plans_count', 0)
            ->assertJsonPath('data.0.in_use', true)
            ->assertJsonPath('data.1.plans_count', 0)
            ->assertJsonPath('data.1.in_use', false);

        $url = "/api/discounts/{$discount->id}";
        $this->putJson($url, ['name' => 'Renombrado'], $this->header)->assertOk()->assertJsonPath('tournaments_count', 3);
        $this->patchJson("{$url}/status", ['is_active' => false], $this->header)->assertOk()->assertJsonPath('tournaments_count', 3);
        $this->getJson($url, $this->header)->assertOk()->assertJsonPath('tournaments_count', 3);
        $this->getJson("/api/discounts/{$unused->id}", $this->header)->assertOk()->assertJsonPath('tournaments_count', 0);
    }

    public function test_a_discount_a_tournament_received_stays_locked_without_plans(): void
    {
        $discount = Discount::factory()->create();
        Tournament::factory()->status(TournamentStatus::FINISHED)->create()->forceFill(['discount_id' => $discount->id])->save();
        $url = "/api/discounts/{$discount->id}";

        foreach ([['percentage' => 40], ['duration_months' => 2], ['duration_type' => 'whole_tournament']] as $change) {
            $this->putJson($url, ['name' => 'Otro'] + $change, $this->header)
                ->assertUnprocessable()->assertJsonPath('error', Message::DISCOUNT_IN_USE_LOCKED);
        }

        $this->putJson($url, ['name' => 'Renombrado'], $this->header)->assertOk()
            ->assertJsonPath('name', 'Renombrado')->assertJsonPath('in_use', true)
            ->assertJsonPath('plans_count', 0)->assertJsonPath('tournaments_count', 1);
    }

    public function test_counts_the_league_plans_in_the_list_and_the_detail(): void
    {
        $discount = Discount::factory()->create();
        LeaguePlan::factory()->count(2)->create()->each(fn (LeaguePlan $plan) => $plan->forceFill(['discount_id' => $discount->id])->save());
        Tournament::factory()->status(TournamentStatus::IN_PROGRESS)->create()->forceFill(['discount_id' => $discount->id])->save();

        $this->getJson('/api/discounts', $this->header)->assertOk()
            ->assertJsonPath('data.0.plans_count', 2)->assertJsonPath('data.0.tournaments_count', 1);
        $this->getJson("/api/discounts/{$discount->id}", $this->header)->assertOk()
            ->assertJsonPath('plans_count', 2)->assertJsonPath('tournaments_count', 1)->assertJsonPath('in_use', true);
    }

    public function test_the_list_does_not_query_per_discount(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/discounts', $this->header)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        Discount::factory()->create();
        // La primera petición carga el usuario; las siguientes lo reutilizan.
        $queries();
        $withOne = $queries();
        Discount::factory()->count(4)->create();

        $this->assertSame($withOne, $queries());
    }

    public function test_the_development_seeder_leaves_the_sample_discounts(): void
    {
        $this->seed(RolesSeeder::class);
        $this->seed(DevelopmentSeeder::class);

        $this->assertDatabaseCount('discounts', 5);
        $this->assertDatabaseHas('discounts', ['name' => 'Descuento 20% todo el torneo', 'percentage' => 20, 'duration_type' => 'whole_tournament', 'duration_months' => null]);
        $this->assertDatabaseHas('discounts', ['name' => 'Dos meses 25%', 'percentage' => 25, 'duration_type' => 'months', 'duration_months' => 2]);
        $this->assertDatabaseHas('discounts', ['name' => 'Primer torneo 50%', 'percentage' => 50, 'duration_type' => 'months', 'duration_months' => 1]);
        $this->assertDatabaseHas('discounts', ['name' => 'Primer torneo 20%', 'percentage' => 20, 'duration_type' => 'whole_tournament']);
        $this->assertDatabaseHas('discounts', ['name' => 'Piloto gratis', 'percentage' => 100, 'duration_type' => 'whole_tournament']);
    }
}
