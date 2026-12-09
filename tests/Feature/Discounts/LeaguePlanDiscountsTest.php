<?php

namespace Tests\Feature\Discounts;

use App\Contracts\Repositories\LeaguePlanRepositoryInterface;
use App\Contracts\Repositories\TournamentRepositoryInterface;
use App\Core\Enum\Message;
use App\Models\Discount;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\Plan;
use App\Models\Registration;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Tournaments\InteractsWithTournaments;
use Tests\Support\RacingTournamentRepository;
use Tests\TestCase;

class LeaguePlanDiscountsTest extends TestCase
{
    use InteractsWithTournaments, RefreshDatabase;

    private League $league;

    /** @var array<string, string> */
    private array $adminHeader;

    /** @var array<string, string> */
    private array $header;

    private Discount $discount;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->league, $this->adminHeader] = $this->leagueWithAdminHeader();
        $this->header = $this->otherUserHeader('1');
        $this->discount = Discount::factory()->create(['name' => 'Mitad', 'percentage' => 50, 'duration_months' => 2]);
        $this->url = "/api/leagues/{$this->league->id}/plans";
    }

    protected function tearDown(): void
    {
        RacingTournamentRepository::$beforeLock = null;

        parent::tearDown();
    }

    /**
     * Las peticiones alternan de usuario: sin olvidar el guard se reutiliza el anterior.
     *
     * @param  array<string, mixed>  $body
     */
    private function asSuperadmin(string $method, string $url, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $url, $body, $this->header);
    }

    private function leaguePlan(int $quantity = 1, ?Discount $discount = null): LeaguePlan
    {
        $id = $this->asSuperadmin('POST', $this->url, [
            'plan_id' => Plan::factory()->create()->id,
            'quantity' => $quantity,
            'discount_id' => ($discount ?? $this->discount)->id,
        ])->assertCreated()->json('id');

        return LeaguePlan::query()->findOrFail($id);
    }

    private function change(LeaguePlan $leaguePlan, array $body): TestResponse
    {
        return $this->asSuperadmin('PUT', "{$this->url}/{$leaguePlan->id}", $body);
    }

    private function tournament(): Tournament
    {
        $tournament = Tournament::factory()->create(['league_id' => $this->league->id]);
        Registration::factory()->count(2)->create(['tournament_id' => $tournament->id, 'group_id' => $tournament->groups()->value('id')]);

        return $tournament;
    }

    private function activate(Tournament $tournament, LeaguePlan $leaguePlan): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->patchJson(
            "/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/status",
            ['status' => 'in_progress', 'league_plan_id' => $leaguePlan->id],
            $this->adminHeader
        );
    }

    private function finish(Tournament $tournament): void
    {
        $this->app['auth']->forgetGuards();
        $this->patchJson("/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/status", ['status' => 'finished'], $this->adminHeader)
            ->assertOk();
    }

    private function assertDiscount(TestResponse $response, bool $applied): void
    {
        $response->assertOk()
            ->assertJsonPath('discount_name', $applied ? 'Mitad' : null)
            ->assertJsonPath('discount_percentage', $applied ? 50 : null)
            ->assertJsonPath('discount_duration_type', $applied ? 'months' : null)
            ->assertJsonPath('discount_duration_months', $applied ? 2 : null);
    }

    public function test_assigning_copies_the_terms_and_the_league_admin_reads_them(): void
    {
        $leaguePlan = $this->leaguePlan(2);
        // El catálogo cambia después (forzado en BD): lo pactado se conserva.
        $this->discount->forceFill(['name' => 'Otro', 'percentage' => 1, 'duration_months' => 9, 'is_active' => false])->save();

        $this->app['auth']->forgetGuards();
        $this->getJson($this->url, $this->adminHeader)->assertOk()
            ->assertJsonPath('0.id', $leaguePlan->id)
            ->assertJsonPath('0.discount', ['id' => $leaguePlan->discount_id, 'name' => 'Mitad', 'percentage' => 50, 'duration_type' => 'months', 'duration_months' => 2])
            ->assertJsonPath('0.discount_uses', 0)
            ->assertJsonPath('0.discount_available', true);
        $this->assertSame($this->discount->id, $leaguePlan->discount_id);
        $this->putJson("{$this->url}/{$leaguePlan->id}", ['discount_id' => null], $this->adminHeader)->assertForbidden();
    }

    public function test_a_league_plan_without_discount(): void
    {
        $this->asSuperadmin('POST', $this->url, ['plan_id' => Plan::factory()->create()->id, 'quantity' => 1])
            ->assertCreated()
            ->assertJsonPath('discount', null)
            ->assertJsonPath('discount_uses', 0)
            ->assertJsonPath('discount_available', false);
    }

    public function test_an_inactive_or_unknown_discount_is_rejected(): void
    {
        $inactive = Discount::factory()->create();
        $inactive->forceFill(['is_active' => false])->save();
        $planId = Plan::factory()->create()->id;

        $this->asSuperadmin('POST', $this->url, ['plan_id' => $planId, 'quantity' => 1, 'discount_id' => $inactive->id])
            ->assertUnprocessable()->assertJsonPath('error', Message::DISCOUNT_INACTIVE_NOT_ASSIGNABLE);
        $this->asSuperadmin('POST', $this->url, ['plan_id' => $planId, 'quantity' => 1, 'discount_id' => 999999])
            ->assertUnprocessable()->assertJsonStructure(['error' => ['discount_id']]);
        $this->assertDatabaseCount('league_plans', 0);

        $leaguePlan = $this->leaguePlan();
        $this->change($leaguePlan, ['quantity' => 5, 'discount_id' => $inactive->id])
            ->assertUnprocessable()->assertJsonPath('error', Message::DISCOUNT_INACTIVE_NOT_ASSIGNABLE);
        $this->assertDatabaseHas('league_plans', ['id' => $leaguePlan->id, 'quantity' => 1, 'discount_id' => $this->discount->id]);
    }

    public function test_the_same_discount_keeps_the_counter_and_another_one_resets_it(): void
    {
        $leaguePlan = $this->leaguePlan(3);
        $this->activate($this->tournament(), $leaguePlan)->assertOk();
        $this->discount->forceFill(['is_active' => false])->save();

        // Reenviar el mismo (aunque ya esté inactivo) o no enviarlo no cambia nada.
        $this->change($leaguePlan, ['discount_id' => $this->discount->id])->assertOk()->assertJsonPath('discount_uses', 1);
        $this->change($leaguePlan, ['quantity' => 4])->assertOk()
            ->assertJsonPath('discount_uses', 1)->assertJsonPath('discount.name', 'Mitad');

        $other = Discount::factory()->create(['name' => 'Otro']);
        $this->change($leaguePlan, ['discount_id' => $other->id])->assertOk()
            ->assertJsonPath('quantity', 4)->assertJsonPath('discount.name', 'Otro')->assertJsonPath('discount_uses', 0);
    }

    public function test_removing_the_discount_clears_it_and_keeps_activated_tournaments(): void
    {
        $leaguePlan = $this->leaguePlan(2);
        $tournament = $this->tournament();
        $this->activate($tournament, $leaguePlan)->assertOk();

        $this->change($leaguePlan, ['discount_id' => null])->assertOk()
            ->assertJsonPath('discount', null)->assertJsonPath('discount_uses', 0)->assertJsonPath('discount_available', false);

        $this->assertDatabaseHas('league_plans', [
            'id' => $leaguePlan->id, 'discount_id' => null, 'discount_name' => null, 'discount_percentage' => null,
            'discount_duration_type' => null, 'discount_duration_months' => null, 'discount_uses' => 0,
        ]);
        $this->assertDatabaseHas('tournaments', ['id' => $tournament->id, 'discount_name' => 'Mitad', 'discount_duration_months' => 2]);
    }

    public function test_each_place_consumes_the_discount_only_once(): void
    {
        $leaguePlan = $this->leaguePlan();
        $first = $this->tournament();
        $this->assertDiscount($this->activate($first, $leaguePlan)->assertJsonMissingPath('discount_id'), true);
        $this->assertSame($this->discount->id, $first->fresh()->discount_id);
        $this->assertSame(1, $leaguePlan->fresh()->discount_uses);

        $this->finish($first);
        $this->assertSame(1, $leaguePlan->fresh()->discount_uses);

        $second = $this->tournament();
        $this->assertDiscount($this->activate($second, $leaguePlan), false);
        $this->assertNull($second->fresh()->discount_id);
        $this->assertSame(1, $leaguePlan->fresh()->discount_uses);
    }

    public function test_two_places_discount_two_tournaments_and_new_places_add_more(): void
    {
        $leaguePlan = $this->leaguePlan(2);

        foreach ([true, true] as $applied) {
            $tournament = $this->tournament();
            $this->assertDiscount($this->activate($tournament, $leaguePlan), $applied);
            $this->finish($tournament);
        }

        $this->assertDiscount($this->activate($this->tournament(), $leaguePlan), false);
        $this->change($leaguePlan, ['quantity' => 3])->assertOk()->assertJsonPath('discount_available', true);
        $this->assertDiscount($this->activate($this->tournament(), $leaguePlan), true);
        $this->assertSame(3, $leaguePlan->fresh()->discount_uses);
    }

    public function test_a_rejected_activation_does_not_consume_the_discount(): void
    {
        $leaguePlan = $this->leaguePlan();
        $leaguePlan->forceFill(['max_teams' => 1])->save();

        $this->activate($this->tournament(), $leaguePlan)->assertUnprocessable();

        $this->assertSame(0, $leaguePlan->fresh()->discount_uses);
    }

    public function test_only_one_of_two_simultaneous_activations_gets_the_last_discount(): void
    {
        // Antes de la primera petición: la ruta conserva el controlador ya creado.
        $this->app->bind(TournamentRepositoryInterface::class, RacingTournamentRepository::class);
        $leaguePlan = $this->leaguePlan(3);
        $this->activate($this->tournament(), $leaguePlan)->assertOk();
        $leaguePlan->forceFill(['discount_uses' => 2])->save();
        [$winner, $loser] = [$this->tournament(), $this->tournament()];

        // La otra petición toma el último uso mientras esta espera el bloqueo de la liga.
        RacingTournamentRepository::$beforeLock = function () use ($winner, $leaguePlan): void {
            $fresh = $leaguePlan->fresh();
            $taken = app(LeaguePlanRepositoryInterface::class)->consumeDiscount($fresh);
            app(TournamentRepositoryInterface::class)->activateWithPlan($winner, $fresh, $taken);
        };

        $this->assertDiscount($this->activate($loser, $leaguePlan), false);
        $this->assertNull(RacingTournamentRepository::$beforeLock);
        $this->assertDatabaseHas('tournaments', ['id' => $winner->id, 'discount_name' => 'Mitad']);
        $this->assertSame(3, $leaguePlan->fresh()->discount_uses);
    }

    public function test_tournaments_without_discount_respond_the_four_fields_as_null(): void
    {
        $old = Tournament::factory()->create(['league_id' => $this->league->id]);
        $old->forceFill(['status' => 'in_progress'])->save();

        $this->app['auth']->forgetGuards();
        $this->assertDiscount($this->getJson("/api/leagues/{$this->league->id}/tournaments/{$old->id}", $this->adminHeader), false);
        $this->finish($old);
    }
}
