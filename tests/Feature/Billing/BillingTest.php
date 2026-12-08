<?php

namespace Tests\Feature\Billing;

use App\Core\Enum\DiscountDuration;
use App\Core\Enum\LeagueStatus;
use App\Core\Enum\Message;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\BillingPeriod;
use App\Models\League;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Tournaments\InteractsWithTournaments;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use InteractsWithTournaments, RefreshDatabase;

    /** @var array<string, string> */
    private array $header;

    protected function setUp(): void
    {
        parent::setUp();

        $this->header = $this->otherUserHeader('1');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function billable(string $start, array $attributes = [], ?League $league = null): Tournament
    {
        $tournament = Tournament::factory()->create([
            'league_id' => $league?->id ?? League::factory(),
            'start_date' => $start,
        ]);
        $tournament->forceFill($attributes + ['status' => TournamentStatus::IN_PROGRESS, 'plan_name' => 'Básico', 'monthly_price' => 399])->save();

        return $tournament;
    }

    public function test_only_the_superadmin_sees_the_billing(): void
    {
        [$league, $header] = $this->leagueWithAdminHeader();
        $tournament = $this->billable('2026-10-01', league: $league);

        foreach (['/api/billing?month=2026-10', '/api/billing/leagues', '/api/billing/upcoming', "/api/billing/tournaments?league_id={$league->id}"] as $url) {
            $this->getJson($url, $header)->assertForbidden();
        }
        $this->getJson("/api/tournaments/{$tournament->id}/billing", $header)->assertForbidden();
    }

    public function test_lists_the_periods_that_start_in_the_month_with_totals(): void
    {
        $alfa = League::factory()->create(['name' => 'Alfa']);
        $beta = League::factory()->create(['name' => 'Beta']);
        $second = $this->billable('2026-09-10', league: $beta);
        $first = $this->billable('2026-10-10', [
            'discount_name' => 'Mitad', 'discount_percentage' => 50,
            'discount_duration_type' => DiscountDuration::MONTHS, 'discount_duration_months' => 1,
        ], $alfa);
        $this->billable('2026-10-30', ['status' => TournamentStatus::PLAYOFFS], $alfa);
        // No facturables: planeación, sin plan y finalizado sin fecha.
        Tournament::factory()->create(['start_date' => '2026-10-05']);
        $this->billable('2026-10-05', ['plan_name' => null, 'monthly_price' => null]);
        $this->billable('2026-10-05', ['status' => TournamentStatus::FINISHED])->forceFill(['finished_at' => null])->saveQuietly();

        $response = $this->getJson('/api/billing?month=2026-10', $this->header)->assertOk()
            ->assertJsonPath('month', '2026-10')
            // Mismo inicio: se ordena por liga. El periodo por iniciar del 30 no aparece.
            ->assertJsonPath('data.*.tournament.id', [$first->id, $second->id])
            ->assertJsonPath('totals', ['total_amount' => 598.5, 'total_list_price' => 798, 'total_discount' => 199.5, 'count' => 2]);

        $this->assertSame([
            'league' => ['id' => $alfa->id, 'name' => 'Alfa'],
            'tournament' => ['id' => $first->id, 'name' => $first->name, 'status' => 'in_progress'],
            'plan_name' => 'Básico',
            'id' => $response->json('data.0.id'),
            'number' => 1,
            'starts_on' => '2026-10-10',
            'ends_on' => '2026-11-09',
            'list_price' => 399,
            'discount' => ['name' => 'Mitad', 'percentage' => 50, 'duration_type' => 'months', 'duration_months' => 1],
            'discount_amount' => 199.5,
            'amount' => 199.5,
            'status' => 'started',
            'payment_status' => 'pending',
            'payment' => null,
            'adjustment' => null,
            'overdue' => true,
            'blocked_from' => '2026-10-25',
        ], $response->json('data.0'));
        $this->assertSame($first->billingPeriods()->where('number', 1)->value('id'), $response->json('data.0.id'));
        $response->assertJsonPath('data.1.number', 2)->assertJsonPath('data.1.status', 'started');

        $this->getJson("/api/billing?month=2026-10&league_id={$beta->id}", $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', [$second->id])->assertJsonPath('totals.total_amount', 399);
        $this->getJson('/api/billing?month=2026-08', $this->header)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('totals.count', 0);
    }

    public function test_a_finished_tournament_is_billed_up_to_its_finish_date(): void
    {
        $tournament = $this->billable('2026-08-31', ['status' => TournamentStatus::FINISHED, 'finished_at' => '2026-09-30 20:00:00']);

        foreach (['2026-08' => 1, '2026-09' => 1, '2026-10' => 0] as $month => $count) {
            $this->getJson("/api/billing?month={$month}", $this->header)->assertOk()->assertJsonCount($count, 'data');
        }

        $this->getJson("/api/tournaments/{$tournament->id}/billing", $this->header)->assertOk()
            ->assertJsonPath('started_count', 2)->assertJsonPath('total_amount_to_date', 798)->assertJsonPath('next_period', null);
    }

    public function test_a_deleted_league_keeps_its_billing(): void
    {
        $tournament = $this->billable('2026-10-01', ['status' => TournamentStatus::FINISHED]);
        $tournament->league->delete();

        $this->getJson('/api/billing?month=2026-10', $this->header)->assertOk()
            ->assertJsonPath('data.0.tournament.id', $tournament->id)
            ->assertJsonPath('data.0.league.name', $tournament->league->name);
    }

    public function test_rejects_an_invalid_month_or_league(): void
    {
        foreach (['', 'month=2026-13', 'month=10-2026', 'month=2026-10-01', 'month='] as $query) {
            $this->getJson("/api/billing?{$query}", $this->header)->assertUnprocessable()->assertJsonStructure(['error' => ['month']]);
        }

        $this->getJson('/api/billing?month=2026-10&league_id=999999', $this->header)->assertUnprocessable()->assertJsonStructure(['error' => ['league_id']]);
    }

    public function test_the_detail_summarizes_the_tournament(): void
    {
        $tournament = $this->billable('2026-09-15', [
            'discount_name' => 'Piloto', 'discount_percentage' => 100, 'discount_duration_type' => DiscountDuration::MONTHS, 'discount_duration_months' => 1,
        ]);

        $this->getJson("/api/tournaments/{$tournament->id}/billing", $this->header)->assertOk()
            ->assertJsonPath('plan_name', 'Básico')
            ->assertJsonPath('monthly_price', 399)
            ->assertJsonPath('discount', ['name' => 'Piloto', 'percentage' => 100, 'duration_type' => 'months', 'duration_months' => 1])
            ->assertJsonPath('started_count', 2)
            ->assertJsonPath('total_amount_to_date', 399)
            ->assertJsonPath('next_period', ['starts_on' => '2026-11-15', 'amount' => 399])
            ->assertJsonPath('periods.*.amount', [0, 399, 399]);
    }

    public function test_the_detail_of_a_tournament_that_is_not_billable(): void
    {
        $planning = Tournament::factory()->create();
        $old = $this->billable('2026-10-01', ['plan_name' => null, 'monthly_price' => null]);
        $undated = $this->billable('2026-10-01', ['status' => TournamentStatus::FINISHED]);
        $undated->forceFill(['finished_at' => null])->saveQuietly();

        foreach ([$planning, $old] as $tournament) {
            $this->getJson("/api/tournaments/{$tournament->id}/billing", $this->header)
                ->assertUnprocessable()->assertJsonPath('error', Message::BILLING_TOURNAMENT_WITHOUT_PLAN);
        }

        $this->getJson("/api/tournaments/{$undated->id}/billing", $this->header)
            ->assertUnprocessable()->assertJsonPath('error', Message::BILLING_TOURNAMENT_WITHOUT_FINISH_DATE);
        $this->getJson('/api/tournaments/999999/billing', $this->header)->assertNotFound();
    }

    public function test_finishing_saves_the_date_from_every_status_that_allows_it(): void
    {
        [$league, $header] = $this->leagueWithAdminHeader();

        foreach ([TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS] as $status) {
            $tournament = Tournament::factory()->status($status)->create(['league_id' => $league->id]);
            $this->assertNull($tournament->finished_at);
            $this->app['auth']->forgetGuards();

            $this->patchJson("/api/leagues/{$league->id}/tournaments/{$tournament->id}/status", ['status' => 'finished'], $header)->assertOk();

            $this->assertSame('2026-10-26 10:00:00', $tournament->fresh()->finished_at?->format('Y-m-d H:i:s'));
        }
    }

    public function test_the_list_does_not_query_per_tournament(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/billing?month=2026-10', $this->header)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->billable('2026-10-01');
        // La primera petición carga el usuario; las siguientes lo reutilizan.
        $queries();
        $withOne = $queries();
        $this->billable('2026-10-02');
        $this->billable('2026-10-03');
        // La primera lectura genera sus periodos; sin nada que crear no hay consultas por torneo.
        $queries();

        $this->assertSame($withOne, $queries());
    }

    public function test_the_month_is_paginated_and_the_totals_cover_all_of_it(): void
    {
        $league = League::factory()->create();
        $ids = collect(range(1, 12))->map(fn (int $day) => $this->billable(sprintf('2026-10-%02d', $day), league: $league)->id)->all();
        $url = '/api/billing?month=2026-10&sort=period';
        $totals = ['total_amount' => 4788, 'total_list_price' => 4788, 'total_discount' => 0, 'count' => 12];

        $this->getJson($url, $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', array_slice($ids, 0, 5))
            ->assertJsonPath('meta.perPage', 5)->assertJsonPath('meta.total', 12)->assertJsonPath('meta.lastPage', 3)
            ->assertJsonPath('totals', $totals);
        $this->getJson("{$url}&page=2", $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', array_slice($ids, 5, 5))->assertJsonPath('totals', $totals);

        foreach ([5 => 5, 10 => 10, 25 => 12] as $perPage => $count) {
            $this->getJson("{$url}&per_page={$perPage}", $this->header)->assertOk()->assertJsonCount($count, 'data');
        }

        foreach (['per_page=1', 'per_page=50', 'per_page=abc', 'per_page=', 'page=0'] as $query) {
            $this->getJson("{$url}&{$query}", $this->header)->assertUnprocessable();
        }
    }

    public function test_filters_by_league_and_tournament(): void
    {
        $tournament = $this->billable('2026-10-01');
        $other = $this->billable('2026-10-02');
        $planning = Tournament::factory()->create(['league_id' => $tournament->league_id]);

        foreach (['/api/billing?month=2026-10&', '/api/billing/upcoming?'] as $url) {
            foreach (["tournament_id={$tournament->id}", "league_id={$tournament->league_id}", "league_id={$tournament->league_id}&tournament_id={$tournament->id}"] as $query) {
                $this->getJson($url.$query, $this->header)->assertOk()
                    ->assertJsonPath('data.*.tournament.id', [$tournament->id])->assertJsonPath('totals.count', 1);
            }

            $this->getJson("{$url}league_id={$tournament->league_id}&tournament_id={$other->id}", $this->header)
                ->assertUnprocessable()->assertJsonPath('error.tournament_id.0', Message::BILLING_FILTER_TOURNAMENT_OTHER_LEAGUE);

            foreach ([$planning->id, 999999] as $id) {
                $this->getJson("{$url}tournament_id={$id}", $this->header)
                    ->assertUnprocessable()->assertJsonPath('error.tournament_id.0', Message::BILLING_FILTER_TOURNAMENT_NOT_BILLABLE);
            }
        }
    }

    public function test_filters_by_payment_status_combined_with_the_other_filters(): void
    {
        $league = League::factory()->create();
        $pending = $this->billable('2026-10-01', league: $league);
        $paid = $this->billable('2026-10-02', [
            'discount_name' => 'Mitad', 'discount_percentage' => 50, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT,
        ], $league);
        $free = $this->billable('2026-10-03', [
            'discount_name' => 'Gratis', 'discount_percentage' => 100, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT,
        ], $league);
        $otherLeague = $this->billable('2026-10-04');
        $url = '/api/billing?month=2026-10&sort=period';
        // La primera lectura genera los periodos; después se marca el pagado.
        $this->getJson($url, $this->header)->assertOk()->assertJsonPath('totals.count', 4);
        $paid->billingPeriods()->toBase()->update(['payment_status' => PaymentStatus::PAID->value]);

        $expected = [
            'pending' => [[$pending->id, $otherLeague->id], [798, 798, 0, 2]],
            'paid' => [[$paid->id], [199.5, 399, 199.5, 1]],
            'no_charge' => [[$free->id], [0, 399, 399, 1]],
        ];

        foreach ($expected as $status => [$ids, [$amount, $listPrice, $discount, $count]]) {
            $this->getJson("{$url}&status={$status}", $this->header)->assertOk()
                ->assertJsonPath('data.*.tournament.id', $ids)
                ->assertJsonPath('data.0.payment_status', $status)
                ->assertJsonPath('meta.total', $count)
                ->assertJsonPath('totals', ['total_amount' => $amount, 'total_list_price' => $listPrice, 'total_discount' => $discount, 'count' => $count]);
        }

        $this->getJson("{$url}&status=pending&league_id={$league->id}", $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', [$pending->id])->assertJsonPath('totals.total_amount', 399);
        $this->getJson("{$url}&status=paid&league_id={$league->id}&tournament_id={$paid->id}", $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', [$paid->id])->assertJsonPath('totals.count', 1);
        $this->getJson("{$url}&status=paid&tournament_id={$pending->id}", $this->header)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('totals.count', 0);
        // Sin valor no filtra.
        $this->getJson("{$url}&status=", $this->header)->assertOk()->assertJsonPath('totals.count', 4);
    }

    public function test_paginates_the_filtered_periods_with_totals_of_all_of_them(): void
    {
        $ids = collect(range(1, 8))->map(fn (int $day) => $this->billable(sprintf('2026-10-%02d', $day))->id)->all();
        $url = '/api/billing?month=2026-10&sort=period';
        $this->getJson($url, $this->header)->assertOk();
        BillingPeriod::query()->whereIn('tournament_id', array_slice($ids, 0, 2))->toBase()->update(['payment_status' => PaymentStatus::PAID->value]);
        $totals = ['total_amount' => 2394, 'total_list_price' => 2394, 'total_discount' => 0, 'count' => 6];

        foreach ([1 => array_slice($ids, 2, 5), 2 => array_slice($ids, 7)] as $page => $expected) {
            $this->getJson("{$url}&status=pending&per_page=5&page={$page}", $this->header)->assertOk()
                ->assertJsonPath('data.*.tournament.id', $expected)
                ->assertJsonPath('meta.total', 6)->assertJsonPath('meta.lastPage', 2)
                ->assertJsonPath('totals', $totals);
        }
    }

    public function test_rejects_an_invalid_payment_status(): void
    {
        foreach (['started', 'upcoming', 'cancelled', 'PAID'] as $status) {
            $this->getJson("/api/billing?month=2026-10&status={$status}", $this->header)
                ->assertUnprocessable()->assertJsonStructure(['error' => ['status']]);
        }
    }

    /**
     * Liga Alfa: Copa (dos con el mismo nombre) y Zeta; liga Beta: Apertura.
     *
     * @return array<string, int>
     */
    private function sortableTournaments(): array
    {
        $alfa = League::factory()->create(['name' => 'Alfa']);
        $beta = League::factory()->create(['name' => 'Beta']);
        $half = ['discount_name' => 'Mitad', 'discount_percentage' => 50, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT];
        $free = ['discount_name' => 'Gratis', 'discount_percentage' => 100, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT];

        // Se crean desordenados para que el id no coincida con el orden esperado.
        return [
            'apertura' => $this->billable('2026-10-02', ['name' => 'Apertura', 'monthly_price' => 1000], $beta)->id,
            'zeta' => $this->billable('2026-10-01', ['name' => 'Zeta'] + $free, $alfa)->id,
            'copaLate' => $this->billable('2026-10-20', ['name' => 'Copa'] + $half, $alfa)->id,
            'copaEarly' => $this->billable('2026-10-05', ['name' => 'Copa'], $alfa)->id,
        ];
    }

    /**
     * @param  array<string, int>  $ids
     * @param  list<string>  $expected
     */
    private function assertBillingOrder(array $ids, string $query, array $expected): void
    {
        $this->getJson("/api/billing?month=2026-10&per_page=25{$query}", $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', array_map(fn (string $key): int => $ids[$key], $expected));
    }

    public function test_orders_by_league_tournament_and_start_by_default(): void
    {
        $ids = $this->sortableTournaments();

        $this->assertBillingOrder($ids, '', ['copaEarly', 'copaLate', 'zeta', 'apertura']);
        // Sin columna, la dirección no cambia el orden por defecto.
        $this->assertBillingOrder($ids, '&direction=desc', ['copaEarly', 'copaLate', 'zeta', 'apertura']);
    }

    public function test_orders_by_each_column_in_both_directions(): void
    {
        $ids = $this->sortableTournaments();
        $this->getJson('/api/billing?month=2026-10', $this->header)->assertOk();
        BillingPeriod::query()->where('tournament_id', $ids['apertura'])->toBase()->update(['payment_status' => PaymentStatus::PAID->value]);

        $expected = [
            'league' => [['copaEarly', 'copaLate', 'zeta', 'apertura'], ['apertura', 'copaEarly', 'copaLate', 'zeta']],
            'tournament' => [['apertura', 'copaEarly', 'copaLate', 'zeta'], ['zeta', 'copaEarly', 'copaLate', 'apertura']],
            'period' => [['zeta', 'apertura', 'copaEarly', 'copaLate'], ['copaLate', 'copaEarly', 'apertura', 'zeta']],
            // 0, 199.5, 399 y 1000: numérico, no como texto.
            'amount' => [['zeta', 'copaLate', 'copaEarly', 'apertura'], ['apertura', 'copaEarly', 'copaLate', 'zeta']],
            // Pendiente, pagado, sin cobro; los empates quedan en el orden por defecto.
            'status' => [['copaEarly', 'copaLate', 'apertura', 'zeta'], ['zeta', 'apertura', 'copaEarly', 'copaLate']],
        ];

        foreach ($expected as $sort => [$ascending, $descending]) {
            $this->assertBillingOrder($ids, "&sort={$sort}", $ascending);
            $this->assertBillingOrder($ids, "&sort={$sort}&direction=asc", $ascending);
            $this->assertBillingOrder($ids, "&sort={$sort}&direction=desc", $descending);
        }
    }

    public function test_the_period_order_uses_the_start_date(): void
    {
        // El 20 de octubre es su periodo 10; el 5 de octubre es el periodo 2 del otro.
        $tenth = $this->billable('2026-01-20');
        $second = $this->billable('2026-09-05');

        $this->getJson('/api/billing?month=2026-10&sort=period', $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', [$second->id, $tenth->id])
            ->assertJsonPath('data.*.number', [2, 10]);
        $this->getJson('/api/billing?month=2026-10&sort=period&direction=desc', $this->header)->assertOk()
            ->assertJsonPath('data.*.number', [10, 2]);
    }

    public function test_ties_stay_stable_between_pages(): void
    {
        $league = League::factory()->create();
        // Empatan en todo: solo el id del periodo los distingue.
        $ids = collect(range(1, 12))->map(fn () => $this->billable('2026-10-01', ['name' => 'Copa'], $league)->id)->all();
        $this->getJson('/api/billing?month=2026-10', $this->header)->assertOk();
        $expected = BillingPeriod::query()->orderBy('id')->pluck('tournament_id')->all();
        $this->assertEqualsCanonicalizing($ids, $expected);

        foreach (['', '&sort=amount', '&sort=status&direction=desc'] as $query) {
            $seen = [];

            foreach ([1, 2, 3] as $page) {
                $seen = [...$seen, ...$this->getJson("/api/billing?month=2026-10&page={$page}{$query}", $this->header)->assertOk()->json('data.*.tournament.id')];
            }

            $this->assertSame($expected, $seen, $query);
        }
    }

    public function test_sorting_combines_with_the_filters_and_keeps_the_totals(): void
    {
        $ids = $this->sortableTournaments();
        $leagueId = Tournament::query()->findOrFail($ids['zeta'])->league_id;
        $url = "/api/billing?month=2026-10&league_id={$leagueId}&status=pending";
        $totals = $this->getJson($url, $this->header)->assertOk()->json('totals');

        $this->getJson("{$url}&sort=amount&direction=desc&per_page=5&page=1", $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', [$ids['copaEarly'], $ids['copaLate']])
            ->assertJsonPath('totals', $totals);
        $this->getJson("{$url}&tournament_id={$ids['copaLate']}&sort=tournament", $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', [$ids['copaLate']]);
    }

    public function test_rejects_an_invalid_sort_or_direction(): void
    {
        foreach (['sort' => ['number', 'starts_on', '-amount', 'league,amount'], 'direction' => ['up', 'DESC']] as $field => $values) {
            foreach ($values as $value) {
                $this->getJson("/api/billing?month=2026-10&{$field}={$value}", $this->header)
                    ->assertUnprocessable()->assertJsonStructure(['error' => [$field]]);
            }
        }
    }

    public function test_the_tournament_options_are_the_billable_ones_of_the_league(): void
    {
        $league = League::factory()->create();
        $running = $this->billable('2026-10-01', ['name' => 'C'], $league);
        $finished = $this->billable('2026-09-01', ['name' => 'A', 'status' => TournamentStatus::FINISHED], $league);
        $playoffs = $this->billable('2026-12-01', ['name' => 'B', 'status' => TournamentStatus::PLAYOFFS], $league);
        $this->billable('2026-10-01', ['plan_name' => null], $league);
        Tournament::factory()->create(['league_id' => $league->id]);
        $this->billable('2026-10-01');

        $this->assertSame([
            ['id' => $finished->id, 'name' => 'A', 'status' => 'finished'],
            ['id' => $playoffs->id, 'name' => 'B', 'status' => 'playoffs'],
            ['id' => $running->id, 'name' => 'C', 'status' => 'in_progress'],
        ], $this->getJson("/api/billing/tournaments?league_id={$league->id}", $this->header)->assertOk()->json());
        $this->getJson('/api/billing/tournaments', $this->header)->assertUnprocessable()->assertJsonStructure(['error' => ['league_id']]);
    }

    public function test_the_league_options_are_the_ones_with_something_billable(): void
    {
        $league = fn (string $name, array $attributes = []) => League::factory()->create(['name' => $name] + $attributes);

        $running = $league('Delta');
        $this->billable('2026-10-01', league: $running);
        $this->billable('2026-10-02', league: $running);
        $finished = $league('Charlie');
        $this->billable('2026-09-01', ['status' => TournamentStatus::FINISHED, 'finished_at' => '2026-09-30'], $finished);
        $inactive = $league('Bravo', ['status' => LeagueStatus::INACTIVE]);
        $this->billable('2026-10-01', ['status' => TournamentStatus::PLAYOFFS], $inactive);
        $deleted = $league('Alfa');
        $this->billable('2026-10-01', league: $deleted);
        $deleted->delete();

        // Sin nada facturable: sin torneos, en planeación, sin plan, finalizado sin fecha y torneo eliminado.
        $league('Sin torneos');
        $this->billable('2026-10-01', ['status' => TournamentStatus::PLANNING], $league('Planeación'));
        $this->billable('2026-10-01', ['plan_name' => null, 'monthly_price' => null], $league('Sin plan'));
        $this->billable('2026-10-01', ['status' => TournamentStatus::FINISHED], $league('Sin fecha'))->forceFill(['finished_at' => null])->saveQuietly();
        $this->billable('2026-10-01', league: $league('Torneo eliminado'))->delete();

        $this->getJson('/api/billing/leagues', $this->header)->assertOk()->assertExactJson([
            ['id' => $deleted->id, 'name' => 'Alfa', 'is_active' => false],
            ['id' => $inactive->id, 'name' => 'Bravo', 'is_active' => false],
            ['id' => $finished->id, 'name' => 'Charlie', 'is_active' => true],
            ['id' => $running->id, 'name' => 'Delta', 'is_active' => true],
        ]);
    }

    public function test_the_league_options_do_not_query_per_league(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/billing/leagues', $this->header)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->billable('2026-10-01');
        // La primera petición carga el usuario; las siguientes lo reutilizan.
        $queries();
        $withOne = $queries();
        $this->billable('2026-10-02');
        $this->billable('2026-10-03');

        $this->assertSame($withOne, $queries());
    }

    public function test_upcoming_has_the_next_charge_of_each_active_tournament(): void
    {
        $discount = fn (float $percentage, DiscountDuration $type, ?int $months) => [
            'discount_name' => 'Promo', 'discount_percentage' => $percentage,
            'discount_duration_type' => $type, 'discount_duration_months' => $months,
        ];
        // Todos cobran el 1 de noviembre salvo el que aún no empieza.
        $league = League::factory()->create(['name' => 'Alfa']);
        $firstMonthOnly = $this->billable('2026-10-01', $discount(50, DiscountDuration::MONTHS, 1), $league);
        $twoMonths = $this->billable('2026-10-01', $discount(50, DiscountDuration::MONTHS, 2), $league);
        $whole = $this->billable('2026-09-01', $discount(20, DiscountDuration::WHOLE_TOURNAMENT, null) + ['status' => TournamentStatus::PLAYOFFS], $league);
        $free = $this->billable('2026-12-15', $discount(100, DiscountDuration::MONTHS, 1), $league);
        $this->billable('2026-10-01', ['status' => TournamentStatus::FINISHED], $league);
        Tournament::factory()->create(['league_id' => $league->id]);

        $response = $this->getJson('/api/billing/upcoming', $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', [$firstMonthOnly->id, $twoMonths->id, $whole->id, $free->id])
            ->assertJsonPath('data.*.number', [2, 2, 3, 1])
            ->assertJsonPath('data.*.amount', [399, 199.5, 319.2, 0])
            ->assertJsonPath('totals', ['total_amount' => 917.7, 'count' => 4]);

        $this->assertSame(
            ['league', 'tournament', 'plan_name', 'number', 'starts_on', 'ends_on', 'list_price', 'discount', 'discount_amount', 'amount'],
            array_keys($response->json('data.0'))
        );
        $response->assertJsonPath('data.3.starts_on', '2026-12-15');
        $response->assertJsonPath('data.0.discount', null)
            ->assertJsonPath('data.1.discount', ['name' => 'Promo', 'percentage' => 50, 'duration_type' => 'months', 'duration_months' => 2])
            ->assertJsonPath('data.2.discount', ['name' => 'Promo', 'percentage' => 20, 'duration_type' => 'whole_tournament', 'duration_months' => null]);
        $this->assertDatabaseCount('billing_periods', 0);
    }

    public function test_upcoming_does_not_query_per_tournament(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/billing/upcoming', $this->header)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->billable('2026-10-01');
        $queries();
        $withOne = $queries();
        $this->billable('2026-10-02');
        $this->billable('2026-10-03');

        $this->assertSame($withOne, $queries());
    }
}
