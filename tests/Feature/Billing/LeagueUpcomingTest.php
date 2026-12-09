<?php

namespace Tests\Feature\Billing;

use App\Contracts\Services\BillingPeriodSyncServiceInterface;
use App\Core\Enum\DiscountDuration;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Tournaments\InteractsWithTournaments;
use Tests\TestCase;

class LeagueUpcomingTest extends TestCase
{
    use InteractsWithTournaments, RefreshDatabase;

    private League $league;

    /** @var array<string, string> */
    private array $header;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->league, $this->header] = $this->leagueWithAdminHeader();
        $this->url = "/api/leagues/{$this->league->id}/billing/upcoming";
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function billable(string $start, array $attributes = [], ?League $league = null): Tournament
    {
        $tournament = Tournament::factory()->create(['league_id' => ($league ?? $this->league)->id, 'start_date' => $start]);
        $tournament->forceFill($attributes + [
            'status' => TournamentStatus::IN_PROGRESS, 'plan_name' => 'Básico', 'max_teams' => 8, 'monthly_price' => 399,
        ])->save();

        return $tournament;
    }

    /**
     * @return array<string, mixed>
     */
    private function discount(float $percentage, DiscountDuration $type, ?int $months = null): array
    {
        return [
            'discount_name' => 'Promo', 'discount_percentage' => $percentage,
            'discount_duration_type' => $type, 'discount_duration_months' => $months,
        ];
    }

    public function test_the_league_admin_sees_the_next_charge_of_each_active_tournament(): void
    {
        $over = $this->billable('2026-10-01', ['name' => 'Beta'] + $this->discount(50, DiscountDuration::MONTHS, 1));
        $twoMonths = $this->billable('2026-10-01', ['name' => 'Alfa'] + $this->discount(50, DiscountDuration::MONTHS, 2));
        $whole = $this->billable('2026-09-01', ['name' => 'Gamma', 'status' => TournamentStatus::PLAYOFFS] + $this->discount(20, DiscountDuration::WHOLE_TOURNAMENT));
        $future = $this->billable('2026-12-15', ['name' => 'Antes por nombre']);
        // No aparecen: planeación, sin plan, finalizado y de otra liga.
        Tournament::factory()->create(['league_id' => $this->league->id]);
        $this->billable('2026-10-01', ['plan_name' => null, 'monthly_price' => null]);
        $this->billable('2026-10-01', ['status' => TournamentStatus::FINISHED]);
        $this->billable('2026-10-01', league: League::factory()->create());

        $response = $this->getJson($this->url, $this->header)->assertOk()
            ->assertJsonPath('data.*.tournament.id', [$twoMonths->id, $over->id, $whole->id, $future->id])
            ->assertJsonPath('data.*.number', [2, 2, 3, 1])
            ->assertJsonPath('data.*.discount_percentage', [50, null, 20, null])
            // Por meses, sin descuento (ya terminó el de un mes), todo el torneo y sin descuento.
            ->assertJsonPath('data.*.discount_duration_type', ['months', null, 'whole_tournament', null])
            ->assertJsonPath('data.*.discount_duration_months', [2, null, null, null])
            ->assertJsonPath('data.*.discount_amount', [199.5, 0, 79.8, 0])
            ->assertJsonPath('data.*.amount', [199.5, 399, 319.2, 399])
            ->assertJsonPath('totals', ['total_amount' => 1316.7, 'count' => 4]);

        // La respuesta exacta: nada de pagos, usuarios ni ids de más.
        $this->assertSame([
            'tournament' => ['id' => $twoMonths->id, 'name' => 'Alfa'],
            'plan_name' => 'Básico',
            'max_teams' => 8,
            'number' => 2,
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-30',
            'list_price' => 399,
            'discount_name' => 'Promo',
            'discount_percentage' => 50,
            'discount_duration_type' => 'months',
            'discount_duration_months' => 2,
            'discount_amount' => 199.5,
            'amount' => 199.5,
        ], $response->json('data.0'));
        $this->assertDatabaseCount('billing_periods', 0);
    }

    public function test_the_superadmin_can_also_see_it(): void
    {
        $tournament = $this->billable('2026-10-01');

        $this->getJson($this->url, $this->otherUserHeader('1'))->assertOk()->assertJsonPath('data.0.tournament.id', $tournament->id);
    }

    public function test_a_league_without_active_tournaments_has_no_charges(): void
    {
        $this->getJson($this->url, $this->header)->assertOk()->assertExactJson(['data' => [], 'totals' => ['total_amount' => 0, 'count' => 0]]);
    }

    public function test_the_admin_cannot_see_another_league(): void
    {
        $other = League::factory()->create();
        $this->billable('2026-10-01', league: $other);

        $this->getJson("/api/leagues/{$other->id}/billing/upcoming", $this->header)->assertForbidden();
        $this->getJson('/api/leagues/999999/billing/upcoming', $this->header)->assertNotFound();
        // La facturación general sigue siendo solo del superadmin.
        $this->getJson('/api/billing/upcoming', $this->header)->assertForbidden();
    }

    public function test_it_does_not_query_per_tournament(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($this->url, $this->header)->assertOk();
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

    public function test_the_admin_reads_the_plan_terms_without_internal_fields(): void
    {
        LeaguePlan::factory()->create(['league_id' => $this->league->id, 'quantity' => 2]);

        $response = $this->getJson("/api/leagues/{$this->league->id}/plans", $this->header)->assertOk()
            ->assertJsonPath('0.quantity', 2)
            ->assertJsonPath('0.occupied', 0)
            ->assertJsonPath('0.available', 2)
            ->assertJsonPath('0.discount', null)
            ->assertJsonPath('0.discount_uses', 0)
            ->assertJsonMissingPath('0.created_by');

        $this->assertEqualsCanonicalizing([
            'id', 'league_id', 'plan_id', 'plan_name', 'max_teams', 'monthly_price', 'quantity', 'occupied', 'available',
            'discount', 'discount_uses', 'discount_available', 'created_at', 'pactado_at',
        ], array_keys($response->json('0')));
    }

    public function test_the_admin_never_receives_payment_or_authorship_fields(): void
    {
        // Datos que sí existen y no deben salir: quién asignó el plan, y un periodo pagado con su autor.
        $superadmin = User::factory()->create();
        $leaguePlan = LeaguePlan::factory()->create(['league_id' => $this->league->id]);
        $leaguePlan->forceFill([
            'created_by' => $superadmin->id, 'discount_name' => 'Promo', 'discount_percentage' => 20,
            'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT,
        ])->save();
        $tournament = $this->billable('2026-10-01', ['league_plan_id' => $leaguePlan->id]);
        app(BillingPeriodSyncServiceInterface::class)->syncTournament($tournament);
        $this->assertSame(1, $tournament->billingPeriods()->toBase()->update([
            'payment_status' => PaymentStatus::PAID->value, 'paid_at' => now(), 'paid_by' => $superadmin->id,
        ]));

        foreach (["/api/leagues/{$this->league->id}/plans", $this->url] as $url) {
            $json = $this->getJson($url, $this->header)->assertOk()->json();
            $this->assertNotEmpty($url === $this->url ? $json['data'] : $json);

            $keys = array_map(fn (int|string $key): string => (string) $key, array_keys(Arr::dot($json)));

            foreach (['created_by', 'paid_by', 'paid_at', 'payment_status'] as $field) {
                $this->assertSame([], preg_grep("/(^|\\.){$field}(\\.|$)/", $keys), "{$url}: {$field}");
            }
        }
    }
}
