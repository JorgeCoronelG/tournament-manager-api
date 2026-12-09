<?php

namespace Tests\Feature\Billing;

use App\Core\Enum\DiscountDuration;
use App\Core\Enum\Message;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\League;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Tournaments\InteractsWithTournaments;
use Tests\TestCase;

class LeagueBillingTest extends TestCase
{
    use InteractsWithBilling, InteractsWithTournaments, RefreshDatabase;

    private League $league;

    /** @var array<string, string> */
    private array $header;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->league, $this->header] = $this->leagueWithAdminHeader();
        $this->url = "/api/leagues/{$this->league->id}/billing?month=2026-10";
    }

    /**
     * Beta (399, pendiente), Alfa (199.5, pagado) y Gama (0, sin cobro); más un torneo de otra liga.
     *
     * @return array<string, Tournament>
     */
    private function scenario(): array
    {
        $discount = fn (float $percentage) => [
            'discount_name' => 'Promo', 'discount_percentage' => $percentage, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT,
        ];
        $tournaments = [
            'beta' => $this->billedTournament('2026-10-01', ['name' => 'Beta'], $this->league),
            'alfa' => $this->billedTournament('2026-10-05', ['name' => 'Alfa'] + $discount(50), $this->league),
            'gama' => $this->billedTournament('2026-10-03', ['name' => 'Gama'] + $discount(100), $this->league),
            'ajeno' => $this->billedTournament('2026-10-01', ['name' => 'Ajeno']),
        ];
        $this->periodOf($tournaments['alfa'])->forceFill([
            'payment_status' => PaymentStatus::PAID, 'paid_on' => '2026-10-08', 'paid_at' => now(), 'paid_by' => 1,
            'payment_method' => 'cash', 'payment_note' => 'Nota reservada',
        ])->save();

        return $tournaments;
    }

    public function test_the_admin_sees_only_the_periods_of_their_league(): void
    {
        $tournaments = $this->scenario();

        $response = $this->getJson($this->url, $this->header)->assertOk()
            ->assertJsonPath('month', '2026-10')
            ->assertJsonPath('data.*.tournament.name', ['Alfa', 'Beta', 'Gama'])
            ->assertJsonPath('totals', ['total_amount' => 598.5, 'total_list_price' => 1197, 'total_discount' => 598.5, 'count' => 3]);

        $this->assertSame([
            'tournament' => ['id' => $tournaments['alfa']->id, 'name' => 'Alfa'],
            'plan_name' => 'Básico',
            'max_teams' => 8,
            'number' => 1,
            'starts_on' => '2026-10-05',
            'ends_on' => '2026-11-04',
            'list_price' => 399,
            'discount' => ['name' => 'Promo', 'percentage' => 50, 'duration_type' => 'whole_tournament', 'duration_months' => null, 'manual' => false],
            'discount_amount' => 199.5,
            'amount' => 199.5,
            'payment_status' => 'paid',
            'paid_on' => '2026-10-08',
            'overdue' => false,
            'blocked_from' => null,
        ], $response->json('data.0'));
        $response->assertJsonPath('data.1.discount', null)->assertJsonPath('data.1.paid_on', null);

        // league_id no amplía ni cambia el alcance.
        $this->getJson("{$this->url}&league_id={$tournaments['ajeno']->league_id}", $this->header)->assertOk()->assertJsonPath('totals.count', 3);
    }

    public function test_filters_orders_and_paginates(): void
    {
        $tournaments = $this->scenario();

        foreach (['pending' => ['Beta'], 'paid' => ['Alfa'], 'no_charge' => ['Gama']] as $status => $names) {
            $this->getJson("{$this->url}&status={$status}", $this->header)->assertOk()
                ->assertJsonPath('data.*.tournament.name', $names)->assertJsonPath('totals.count', 1);
        }

        $this->getJson("{$this->url}&tournament_id={$tournaments['beta']->id}", $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.name', ['Beta'])->assertJsonPath('totals.total_amount', 399);

        $orders = [
            'sort=tournament&direction=desc' => ['Gama', 'Beta', 'Alfa'],
            'sort=period' => ['Beta', 'Gama', 'Alfa'],
            'sort=amount' => ['Gama', 'Alfa', 'Beta'],
            'sort=status' => ['Beta', 'Alfa', 'Gama'],
        ];

        foreach ($orders as $query => $names) {
            $this->getJson("{$this->url}&{$query}", $this->header)->assertOk()->assertJsonPath('data.*.tournament.name', $names);
        }

        foreach (range(1, 3) as $day) {
            $this->billedTournament("2026-10-1{$day}", ['name' => "Zeta {$day}"], $this->league);
        }

        $this->getJson("{$this->url}&page=2", $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.name', ['Zeta 3'])
            ->assertJsonPath('meta.perPage', 5)->assertJsonPath('meta.total', 6)->assertJsonPath('totals.count', 6);
        $this->getJson("{$this->url}&per_page=10", $this->header)->assertOk()->assertJsonCount(6, 'data');
    }

    public function test_rejects_invalid_parameters(): void
    {
        $foreign = $this->billedTournament('2026-10-01');

        foreach (['sort=league', 'direction=up', 'status=started', 'per_page=50', 'month=2026-13'] as $query) {
            $this->getJson("{$this->url}&{$query}", $this->header)->assertUnprocessable();
        }

        $this->getJson("{$this->url}&tournament_id={$foreign->id}", $this->header)
            ->assertUnprocessable()->assertJsonPath('error.tournament_id.0', Message::BILLING_FILTER_TOURNAMENT_NOT_BILLABLE);
    }

    public function test_it_generates_the_missing_periods_of_the_league_only(): void
    {
        $own = $this->billedTournament('2026-10-01', league: $this->league);
        $foreign = $this->billedTournament('2026-10-01');
        DB::table('billing_periods')->delete();

        $this->getJson($this->url, $this->header)->assertOk()->assertJsonPath('totals.count', 1);

        $this->assertSame(1, $own->billingPeriods()->count());
        $this->assertSame(0, $foreign->billingPeriods()->count());
    }

    public function test_the_tournament_options_are_the_billable_ones_of_the_league(): void
    {
        $this->scenario();
        Tournament::factory()->create(['league_id' => $this->league->id]);

        $this->getJson("/api/leagues/{$this->league->id}/billing/tournaments", $this->header)->assertOk()
            ->assertJsonPath('*.name', ['Alfa', 'Beta', 'Gama']);
    }

    public function test_the_detail_has_the_snapshot_the_saved_periods_and_the_next_one(): void
    {
        $tournament = $this->billedTournament('2026-09-10', [
            'discount_name' => 'Primer mes', 'discount_percentage' => 50,
            'discount_duration_type' => DiscountDuration::MONTHS, 'discount_duration_months' => 1,
        ], $this->league);

        $this->getJson("/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/billing", $this->header)->assertOk()
            ->assertJsonPath('tournament.id', $tournament->id)
            ->assertJsonPath('plan_name', 'Básico')
            ->assertJsonPath('monthly_price', 399)
            ->assertJsonPath('discount', ['name' => 'Primer mes', 'percentage' => 50, 'duration_type' => 'months', 'duration_months' => 1])
            ->assertJsonPath('periods.*.number', [1, 2])
            ->assertJsonPath('periods.*.payment_status', ['pending', 'pending'])
            ->assertJsonPath('next_period.number', 3)
            ->assertJsonPath('next_period.amount', 399)
            ->assertJsonPath('next_period.payment_status', null);
    }

    public function test_a_manual_adjustment_is_only_flagged(): void
    {
        $tournament = $this->billedTournament('2026-10-01', [
            'discount_name' => 'Promo', 'discount_percentage' => 10, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT,
        ], $this->league);
        $period = $this->periodOf($tournament);
        $this->putJson("/api/tournaments/{$tournament->id}/billing/periods/{$period->id}/adjustment", ['percentage' => 50, 'reason' => 'Motivo reservado'], $this->otherUserHeader('1'))->assertOk();
        $this->app['auth']->forgetGuards();

        $this->getJson($this->url, $this->header)->assertOk()->assertJsonPath('data.0.discount', [
            'name' => 'Ajuste manual', 'percentage' => 50, 'duration_type' => null, 'duration_months' => null, 'manual' => true,
        ]);
    }

    public function test_the_admin_never_receives_internal_fields(): void
    {
        $tournament = $this->scenario()['alfa'];
        $this->periodOf($tournament)->forceFill([
            'adjusted_at' => now(), 'adjusted_by' => 1, 'adjustment_reason' => 'Motivo reservado', 'original_amount' => 399,
        ])->save();

        foreach ([$this->url, "/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/billing"] as $url) {
            $content = (string) $this->getJson($url, $this->header)->assertOk()->getContent();

            foreach (['paid_by', 'paid_at', 'method', '"note"', 'payment_note', 'adjust', 'reason', 'original', 'reservad'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $content, "{$url}: {$hidden}");
            }
        }
    }

    public function test_another_league_is_not_accessible(): void
    {
        $other = League::factory()->create();
        $foreign = $this->billedTournament('2026-10-01', league: $other);

        foreach (['billing?month=2026-10', 'billing/tournaments', "tournaments/{$foreign->id}/billing"] as $path) {
            $this->getJson("/api/leagues/{$other->id}/{$path}", $this->header)->assertForbidden();
        }

        // Torneo ajeno bajo la propia liga.
        $this->getJson("/api/leagues/{$this->league->id}/tournaments/{$foreign->id}/billing", $this->header)->assertNotFound();
    }

    public function test_the_superadmin_can_also_read_them(): void
    {
        $tournament = $this->billedTournament('2026-10-01', ['status' => TournamentStatus::PLAYOFFS], $this->league);
        $header = $this->otherUserHeader('1');

        foreach ([$this->url, "/api/leagues/{$this->league->id}/billing/tournaments", "/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/billing"] as $url) {
            $this->getJson($url, $header)->assertOk();
        }
    }

    public function test_it_does_not_query_per_period(): void
    {
        $tournament = $this->billedTournament('2026-09-01', league: $this->league);
        $detail = "/api/leagues/{$this->league->id}/tournaments/{$tournament->id}/billing";
        $queries = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url, $this->header)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $queries($this->url);
        $list = $queries($this->url);
        $this->billedTournament('2026-10-02', league: $this->league);
        $this->billedTournament('2026-10-03', league: $this->league);
        $queries($this->url);
        $this->assertSame($list, $queries($this->url));

        $short = $queries($detail);
        $this->travelTo('2027-02-26 10:00:00');
        $queries($detail);
        $this->assertSame($short, $queries($detail));
    }
}
