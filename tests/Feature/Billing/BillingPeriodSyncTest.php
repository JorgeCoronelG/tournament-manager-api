<?php

namespace Tests\Feature\Billing;

use App\Contracts\Repositories\BillingPeriodRepositoryInterface;
use App\Contracts\Services\BillingPeriodSyncServiceInterface;
use App\Contracts\Services\BillingServiceInterface;
use App\Core\Enum\DiscountDuration;
use App\Core\Enum\TournamentStatus;
use App\Models\BillingPeriod;
use App\Models\LeaguePlan;
use App\Models\Registration;
use App\Models\Tournament;
use App\Models\User;
use App\Repositories\BillingPeriodRepository;
use Database\Seeders\DevelopmentSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Tournaments\InteractsWithTournaments;
use Tests\TestCase;

class BillingPeriodSyncTest extends TestCase
{
    use InteractsWithTournaments, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function billable(string $start, array $attributes = []): Tournament
    {
        $tournament = Tournament::factory()->create(['start_date' => $start]);
        $tournament->forceFill($attributes + ['status' => TournamentStatus::IN_PROGRESS, 'plan_name' => 'Básico', 'monthly_price' => 399])->save();

        return $tournament;
    }

    private function sync(Tournament $tournament): int
    {
        return app(BillingPeriodSyncServiceInterface::class)->syncTournament($tournament);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return array_values(BillingPeriod::query()->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_creates_the_started_periods_once_and_never_changes_them(): void
    {
        $tournament = $this->billable('2026-08-15');

        $this->assertSame(3, $this->sync($tournament));
        $rows = $this->rows();
        $this->assertSame(0, $this->sync($tournament->fresh()));
        $this->assertSame($rows, $this->rows());

        $tournament->forceFill(['monthly_price' => 999, 'discount_percentage' => 100, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT])->save();
        $this->travelTo('2026-11-20 03:00:00');

        $this->assertSame(1, $this->sync($tournament->fresh()));
        $this->assertSame($rows, array_slice($this->rows(), 0, 3));
        $this->assertDatabaseHas('billing_periods', ['number' => 4, 'amount' => 0, 'list_price' => 999, 'payment_status' => 'no_charge']);
        $this->assertDatabaseHas('billing_periods', ['number' => 1, 'amount' => 399, 'payment_status' => 'pending', 'paid_at' => null, 'paid_by' => null]);
    }

    public function test_a_collision_with_another_run_neither_duplicates_nor_fails(): void
    {
        $tournament = $this->billable('2026-09-15');
        $this->sync($tournament->fresh());
        // La otra ejecución ya insertó después de que esta leyó que no había ninguno.
        $tournament->setRelation('billingPeriods', new Collection);

        $this->assertSame(0, $this->sync($tournament));
        $this->assertDatabaseCount('billing_periods', 2);
    }

    public function test_the_command_covers_running_and_finished_tournaments_without_duplicates(): void
    {
        $running = $this->billable('2026-09-01');
        $playoffs = $this->billable('2026-10-26', ['status' => TournamentStatus::PLAYOFFS]);
        $finished = $this->billable('2026-06-01', ['status' => TournamentStatus::FINISHED, 'finished_at' => '2026-07-15 12:00:00']);
        $this->billable('2026-12-01');
        $this->billable('2026-09-01', ['plan_name' => null]);

        $this->artisan('billing:generate')->expectsOutput('billing:generate: 5 periodos nuevos, 0 torneos con error.')->assertSuccessful();
        $this->artisan('billing:generate')->expectsOutput('billing:generate: 0 periodos nuevos, 0 torneos con error.')->assertSuccessful();

        foreach ([[$running, 2], [$playoffs, 1], [$finished, 2]] as [$tournament, $count]) {
            $this->assertSame($count, $tournament->billingPeriods()->count());
        }
    }

    public function test_activating_and_finishing_save_the_periods(): void
    {
        [$league, $header] = $this->leagueWithAdminHeader();
        $tournament = Tournament::factory()->create(['league_id' => $league->id]);
        Registration::factory()->count(2)->create(['tournament_id' => $tournament->id, 'group_id' => $tournament->groups()->value('id')]);
        $leaguePlan = LeaguePlan::factory()->create(['league_id' => $league->id, 'monthly_price' => 249]);
        $url = "/api/leagues/{$league->id}/tournaments/{$tournament->id}/status";

        $this->patchJson($url, ['status' => 'in_progress', 'league_plan_id' => $leaguePlan->id], $header)->assertOk();

        $this->assertDatabaseHas('billing_periods', ['tournament_id' => $tournament->id, 'league_id' => $league->id, 'number' => 1, 'starts_on' => '2026-10-26', 'amount' => 249]);

        // Sin cron entre medias, finalizar completa lo iniciado hasta ese día.
        $this->travelTo('2026-12-26 09:00:00');
        $this->patchJson($url, ['status' => 'finished'], $header)->assertOk();

        $this->assertSame([1, 2, 3], $tournament->billingPeriods()->orderBy('number')->pluck('number')->all());
    }

    public function test_reading_regenerates_missing_rows_and_keeps_saved_amounts(): void
    {
        $header = $this->otherUserHeader('1');
        $tournament = $this->billable('2026-09-10');
        $urls = ['/api/billing?month=2026-10', "/api/tournaments/{$tournament->id}/billing"];
        // Al regenerarse, el periodo recibe otro id: se compara todo lo demás.
        $withoutIds = function (array $json) use (&$withoutIds): array {
            unset($json['id']);

            return array_map(fn (mixed $value) => is_array($value) ? $withoutIds($value) : $value, $json);
        };
        $read = fn () => array_map(fn (string $url) => $withoutIds($this->getJson($url, $header)->assertOk()->json()), $urls);
        $before = $read();

        BillingPeriod::query()->delete();

        $this->assertSame($before, $read());
        $this->assertDatabaseCount('billing_periods', 2);

        $tournament->forceFill(['monthly_price' => 500])->save();

        // Lo guardado no cambia; solo el próximo usa el precio nuevo.
        $this->getJson($urls[1], $header)->assertOk()
            ->assertJsonPath('periods.*.amount', [399, 399, 500])
            ->assertJsonPath('periods.*.payment_status', ['pending', 'pending', null])
            ->assertJsonPath('total_amount_to_date', 798);
        $this->getJson('/api/billing?month=2026-11', $header)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/billing/upcoming', $header)->assertOk()->assertJsonPath('totals.total_amount', 500);
    }

    public function test_saved_periods_survive_a_deleted_league_and_a_tournament_without_plan(): void
    {
        $header = $this->otherUserHeader('1');
        $tournament = $this->billable('2026-10-01', ['status' => TournamentStatus::FINISHED]);
        $this->sync($tournament);
        $tournament->forceFill(['plan_name' => null])->save();
        $tournament->league->delete();

        $this->getJson('/api/billing?month=2026-10', $header)->assertOk()->assertJsonPath('totals.count', 1);
        $this->getJson("/api/tournaments/{$tournament->id}/billing", $header)->assertOk()->assertJsonPath('started_count', 1);
        $this->assertDatabaseCount('billing_periods', 1);
    }

    public function test_the_development_seeder_leaves_a_billing_history(): void
    {
        $this->travelTo('2026-12-04 12:00:00');
        $this->seed(RolesSeeder::class);
        $this->seed(DevelopmentSeeder::class);

        // Por torneo: periodos pagados, pendientes y sin cobro.
        $expected = [
            'Apertura - 5 meses, todo pagado' => [6, 0, 0],
            'Torneo finalizado' => [6, 0, 0],
            'Torneo con descuento primer mes' => [5, 0, 0],
            'Torneo descuento 2 meses' => [4, 0, 0],
            'Torneo recién iniciado' => [1, 0, 0],
            'Torneo piloto gratis' => [0, 0, 4],
            // Su último periodo pendiente quedó ajustado al 100%.
            'Torneo inicio día 31' => [3, 0, 1],
            'Torneo con inicio futuro' => [0, 0, 0],
            'Torneo con 20% todo el torneo' => [2, 0, 0],
        ];
        $tournaments = Tournament::query()
            ->whereHas('league', fn ($query) => $query->where('name', 'like', 'Liga Facturación%'))
            ->get()->keyBy('name');
        $this->assertEqualsCanonicalizing(array_keys($expected), $tournaments->keys()->all());

        foreach ($expected as $name => $counts) {
            $this->assertSame($counts, array_map(
                fn (string $status) => $tournaments[$name]->billingPeriods()->where('payment_status', $status)->count(),
                ['paid', 'pending', 'no_charge']
            ), $name);
        }

        $this->assertSame(
            ['2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30'],
            $tournaments['Torneo inicio día 31']->billingPeriods()->orderBy('number')->get()->map(fn (BillingPeriod $period) => $period->starts_on->toDateString())->all()
        );
        $this->assertSame(0, LeaguePlan::query()->whereColumn('discount_uses', '>', 'quantity')->count());

        // Ajustes de ejemplo: uno al 50% (después se paga) y otro al 100% (sin cobro), con su original.
        $adjusted = BillingPeriod::query()->whereNotNull('adjusted_at')->orderBy('id')->get();
        $this->assertSame([50.0, 100.0], $adjusted->pluck('discount_percentage')->sort()->values()->all());
        $this->assertSame(['paid', 'no_charge'], $adjusted->sortBy('discount_percentage')->pluck('payment_status')->map->value->values()->all());
        $this->assertNotNull($adjusted->first()?->original_amount);
        $this->assertNotNull($adjusted->first()?->adjustment_reason);

        // Los pagados tienen fecha, método (los tres), nota y quién los registró; solo las dos ligas de cobranza tienen pendientes.
        $paid = BillingPeriod::query()->where('payment_status', 'paid')->get();
        $this->assertSame(0, $paid->filter(fn (BillingPeriod $period) => $period->paid_on === null || $period->payment_method === null || $period->payment_note === null || $period->paid_by === null)->count());
        $this->assertEqualsCanonicalizing(['cash', 'transfer', 'other'], $paid->pluck('payment_method')->map->value->unique()->values()->all());
        $this->assertSame(2, BillingPeriod::query()->where('payment_status', 'pending')->distinct()->count('league_id'));

        $debts = BillingPeriod::query()->where('payment_status', 'pending')->with('tournament.league')->get()
            ->map(fn (BillingPeriod $period) => $period->tournament?->league?->name.' / '.$period->tournament?->name)
            ->unique()->sort()->values()->all();
        $this->assertSame([
            'Liga Cobranza / Torneo en gracia',
            'Liga Cobranza / Torneo suspendido',
            'Liga Cobranza Finalizada / Torneo finalizado con adeudo',
        ], $debts);

        $discounted = $tournaments['Torneo con 20% todo el torneo'];
        $amount = round((float) $discounted->monthly_price * 0.8, 2);
        $leaguePlan = LeaguePlan::query()->findOrFail($discounted->league_plan_id);
        $this->assertSame([1, 1], [$leaguePlan->quantity, $leaguePlan->discount_uses]);

        foreach ($discounted->billingPeriods()->get() as $period) {
            $this->assertEquals([20, $amount], [$period->discount_percentage, (float) $period->amount]);
        }

        $upcoming = app(BillingServiceInterface::class)->upcomingCharges(null, $discounted->id)['rows'];
        $this->assertCount(1, $upcoming);
        $this->assertSame($amount, $upcoming[0]['period']->amount);

        $header = $this->authHeader(User::query()->where('email', 'admin@example.com')->firstOrFail()->createToken('t')->plainTextToken);
        $statuses = fn (string $month) => collect($this->getJson("/api/billing?month={$month}&per_page=25", $header)->assertOk()->json('data'))
            ->pluck('payment_status');
        $this->assertContains('pending', $statuses('2026-11'));
        $this->assertContains('paid', $statuses('2026-09'));

        $upcoming = collect($this->getJson('/api/billing/upcoming', $header)->assertOk()->json('data'))->pluck('tournament.name');
        $this->assertContains('Torneo con inicio futuro', $upcoming);
        $this->assertNotContains('Torneo finalizado', $upcoming);
        $this->getJson("/api/tournaments/{$tournaments['Torneo con descuento primer mes']->id}/billing", $header)->assertOk()
            ->assertJsonPath('periods.0.discount.percentage', 50)->assertJsonPath('periods.1.discount', null);

        $tables = ['leagues', 'tournaments', 'teams', 'users', 'league_plans', 'billing_periods', 'matches'];
        $snapshot = fn () => [
            array_map(fn (string $table) => DB::table($table)->count(), $tables),
            DB::table('billing_periods')->orderBy('id')->get(['id', 'payment_status', 'paid_at'])->toJson(),
        ];
        $before = $snapshot();

        $this->seed(DevelopmentSeeder::class);

        $this->assertSame($before, $snapshot());
    }

    public function test_a_failing_tournament_does_not_stop_the_others_and_fails_the_command(): void
    {
        $broken = $this->billable('2026-10-01');
        $healthy = $this->billable('2026-10-01');
        $repository = new class(new BillingPeriod) extends BillingPeriodRepository
        {
            public int $brokenId = 0;

            public function insertMissing(array $rows): int
            {
                if (($rows[0]['tournament_id'] ?? null) === $this->brokenId) {
                    throw new RuntimeException('Falla simulada');
                }

                return parent::insertMissing($rows);
            }
        };
        $repository->brokenId = $broken->id;
        $this->app->instance(BillingPeriodRepositoryInterface::class, $repository);

        $this->artisan('billing:generate')->expectsOutput('billing:generate: 1 periodos nuevos, 1 torneos con error.')->assertFailed();

        $this->assertSame(1, $healthy->billingPeriods()->count());
        $this->assertSame(0, $broken->billingPeriods()->count());
    }

    public function test_the_command_is_scheduled_once_at_three_in_mexico_city(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event) => str_contains((string) $event->command, 'billing:generate')
        ));

        $this->assertCount(1, $events);
        $this->assertSame('0 3 * * *', $events[0]->expression);
        $this->assertSame('America/Mexico_City', $events[0]->timezone);
        $this->assertTrue($events[0]->withoutOverlapping);
    }
}
