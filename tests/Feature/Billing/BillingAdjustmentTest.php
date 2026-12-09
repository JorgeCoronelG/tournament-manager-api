<?php

namespace Tests\Feature\Billing;

use App\Contracts\Services\BillingPeriodSyncServiceInterface;
use App\Core\Enum\DiscountDuration;
use App\Core\Enum\Message;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\BillingPeriod;
use App\Models\LeaguePlan;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Tournaments\InteractsWithTournaments;
use Tests\TestCase;

class BillingAdjustmentTest extends TestCase
{
    use InteractsWithTournaments, RefreshDatabase;

    /** @var array<string, string> */
    private array $header;

    private Tournament $tournament;

    /** Periodo 2 del torneo: empieza el 10 de octubre. */
    private BillingPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();

        $this->header = $this->otherUserHeader('1');
        // Dos periodos de 399, con 10% de descuento del plan.
        $this->tournament = $this->billable('2026-09-10', [
            'discount_name' => 'Promo', 'discount_percentage' => 10, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT,
        ]);
        $this->period = $this->tournament->billingPeriods()->where('number', 2)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function billable(string $start, array $attributes = []): Tournament
    {
        $tournament = Tournament::factory()->create(['start_date' => $start]);
        $tournament->forceFill($attributes + ['status' => TournamentStatus::IN_PROGRESS, 'plan_name' => 'Básico', 'monthly_price' => 399])->save();
        app(BillingPeriodSyncServiceInterface::class)->syncTournament($tournament);

        return $tournament;
    }

    private function url(?BillingPeriod $period = null, ?Tournament $tournament = null): string
    {
        return '/api/tournaments/'.($tournament ?? $this->tournament)->id.'/billing/periods/'.($period ?? $this->period)->id.'/adjustment';
    }

    /**
     * @return array<string, mixed>
     */
    private function body(float|int $percentage, string $reason = 'Acuerdo con la liga'): array
    {
        return ['percentage' => $percentage, 'reason' => $reason];
    }

    public function test_adjusts_with_zero_an_intermediate_percentage_and_one_hundred(): void
    {
        // [porcentaje, descuento, importe, estado]
        foreach ([[0, 0, 399, 'pending'], [25, 99.75, 299.25, 'pending'], [33.33, 132.99, 266.01, 'pending'], [100, 399, 0, 'no_charge']] as [$percentage, $discount, $amount, $status]) {
            $this->putJson($this->url(), $this->body($percentage), $this->header)->assertOk()
                ->assertJsonPath('id', $this->period->id)
                ->assertJsonPath('discount.name', 'Ajuste manual')
                ->assertJsonPath('discount.percentage', $percentage)
                ->assertJsonPath('discount_amount', $discount)
                ->assertJsonPath('amount', $amount)
                ->assertJsonPath('payment_status', $status)
                ->assertJsonPath('adjustment.reason', 'Acuerdo con la liga')
                ->assertJsonPath('adjustment.adjusted_by.id', 1);

            $this->assertDatabaseHas('billing_periods', [
                'id' => $this->period->id, 'discount_name' => 'Ajuste manual', 'discount_percentage' => $percentage,
                'discount_amount' => $discount, 'amount' => $amount, 'payment_status' => $status, 'adjusted_by' => 1,
            ]);
        }
    }

    public function test_it_only_touches_that_period_and_never_the_plan(): void
    {
        $other = $this->tournament->billingPeriods()->where('number', 1)->firstOrFail();
        $before = [$other->getAttributes(), $this->tournament->fresh()?->getAttributes()];

        $this->putJson($this->url(), $this->body(50), $this->header)->assertOk();

        $this->assertSame($before, [$other->fresh()?->getAttributes(), $this->tournament->fresh()?->getAttributes()]);
    }

    public function test_a_second_adjustment_keeps_the_original_values(): void
    {
        $this->putJson($this->url(), $this->body(20, 'Primer motivo'), $this->header)->assertOk();
        $this->travel(2)->days();
        $response = $this->putJson($this->url(), $this->body(50, 'Segundo motivo'), $this->header)->assertOk()
            ->assertJsonPath('adjustment.reason', 'Segundo motivo')
            ->assertJsonPath('amount', 199.5);

        // Lo que tenía el plan, no el primer ajuste.
        $this->assertSame(
            ['discount_name' => 'Promo', 'discount_percentage' => 10, 'discount_amount' => 39.9, 'amount' => 359.1],
            $response->json('adjustment.original')
        );
        $this->assertDatabaseHas('billing_periods', ['id' => $this->period->id, 'original_discount_name' => 'Promo', 'original_amount' => 359.1]);
    }

    public function test_removing_the_adjustment_restores_everything_and_the_status(): void
    {
        $original = $this->period->getAttributes();
        $this->putJson($this->url(), $this->body(100), $this->header)->assertOk()->assertJsonPath('payment_status', 'no_charge');

        $this->deleteJson($this->url(), [], $this->header)->assertOk()
            ->assertJsonPath('discount', ['name' => 'Promo', 'percentage' => 10])
            ->assertJsonPath('amount', 359.1)
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('adjustment', null);

        $restored = $this->period->fresh()?->getAttributes() ?? [];
        $this->assertSame(
            array_diff_key($original, ['updated_at' => 1]),
            array_diff_key($restored, ['updated_at' => 1])
        );
        $this->assertNull($restored['adjusted_at']);
        $this->assertNull($restored['original_amount']);
    }

    public function test_removing_restores_a_free_period_as_no_charge(): void
    {
        $free = $this->billable('2026-09-10', [
            'discount_name' => 'Gratis', 'discount_percentage' => 100, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT,
        ]);
        $period = $free->billingPeriods()->firstOrFail();
        $this->assertSame(PaymentStatus::NO_CHARGE, $period->payment_status);

        // Un periodo sin cobro también se puede ajustar: pasa a pendiente.
        $this->putJson($this->url($period, $free), $this->body(0), $this->header)->assertOk()->assertJsonPath('payment_status', 'pending');
        $this->deleteJson($this->url($period, $free), [], $this->header)->assertOk()
            ->assertJsonPath('amount', 0)->assertJsonPath('payment_status', 'no_charge');
    }

    public function test_a_paid_period_cannot_be_adjusted_nor_restored(): void
    {
        $this->putJson($this->url(), $this->body(50), $this->header)->assertOk();
        $this->period->forceFill(['payment_status' => PaymentStatus::PAID, 'paid_at' => now(), 'paid_by' => 1])->save();
        $before = $this->period->fresh()?->getAttributes();

        $this->putJson($this->url(), $this->body(10), $this->header)
            ->assertUnprocessable()->assertJsonPath('error', Message::BILLING_PERIOD_PAID_NOT_ADJUSTABLE);
        $this->deleteJson($this->url(), [], $this->header)
            ->assertUnprocessable()->assertJsonPath('error', Message::BILLING_PERIOD_PAID_NOT_ADJUSTABLE);

        $this->assertSame($before, $this->period->fresh()?->getAttributes());
    }

    public function test_a_period_without_adjustment_cannot_be_restored(): void
    {
        $this->deleteJson($this->url(), [], $this->header)
            ->assertUnprocessable()->assertJsonPath('error', Message::BILLING_PERIOD_NOT_ADJUSTED);
    }

    public function test_the_period_of_another_tournament_is_not_found(): void
    {
        $other = $this->billable('2026-09-10');
        $foreign = $other->billingPeriods()->firstOrFail();
        $before = $foreign->getAttributes();

        $this->putJson($this->url($foreign), $this->body(50), $this->header)->assertNotFound();
        $this->deleteJson($this->url($foreign), [], $this->header)->assertNotFound();
        $this->putJson("/api/tournaments/{$this->tournament->id}/billing/periods/999999/adjustment", $this->body(50), $this->header)->assertNotFound();
        $this->putJson("/api/tournaments/999999/billing/periods/{$this->period->id}/adjustment", $this->body(50), $this->header)->assertNotFound();
        $this->assertSame($before, $foreign->fresh()?->getAttributes());
    }

    public function test_validates_the_percentage_and_the_reason(): void
    {
        foreach ([-1, 100.01, 101, 10.123, 'abc', null] as $percentage) {
            $this->putJson($this->url(), ['percentage' => $percentage, 'reason' => 'Acuerdo con la liga'], $this->header)
                ->assertUnprocessable()->assertJsonStructure(['error' => ['percentage']]);
        }

        foreach ([null, '', '     ', 'abcd', '  ab  ', str_repeat('a', 501)] as $reason) {
            $this->putJson($this->url(), ['percentage' => 10, 'reason' => $reason], $this->header)
                ->assertUnprocessable()->assertJsonStructure(['error' => ['reason']]);
        }

        $this->putJson($this->url(), ['percentage' => 10], $this->header)->assertUnprocessable()->assertJsonStructure(['error' => ['reason']]);
        $this->putJson($this->url(), ['reason' => 'Acuerdo con la liga'], $this->header)->assertUnprocessable()->assertJsonStructure(['error' => ['percentage']]);
        $this->assertDatabaseMissing('billing_periods', ['discount_name' => 'Ajuste manual']);

        // Los límites sí valen; el motivo se guarda sin espacios sobrantes.
        foreach ([[0, 'abcde'], [100, str_repeat('á', 500)], [12.5, '  Con espacios  '], [12.34, 'Dos decimales']] as [$percentage, $reason]) {
            $this->putJson($this->url(), ['percentage' => $percentage, 'reason' => $reason], $this->header)->assertOk()
                ->assertJsonPath('adjustment.reason', trim($reason));
        }
    }

    public function test_only_the_superadmin_can_adjust(): void
    {
        [, $header] = $this->leagueWithAdminHeader();
        $before = $this->period->getAttributes();

        $this->putJson($this->url(), $this->body(50), $header)->assertForbidden();
        $this->deleteJson($this->url(), [], $header)->assertForbidden();
        $this->assertSame($before, $this->period->fresh()?->getAttributes());
    }

    public function test_generating_the_periods_never_overwrites_an_adjusted_one(): void
    {
        $this->putJson($this->url(), $this->body(50), $this->header)->assertOk();
        $adjusted = $this->period->fresh()?->getAttributes();
        // Todo lo que podría hacer que se recalculara.
        $this->tournament->forceFill(['monthly_price' => 999, 'discount_percentage' => null, 'discount_name' => null])->save();
        $this->travelTo('2026-12-30 10:00:00');

        $this->artisan('billing:generate')->assertSuccessful();

        $this->assertSame($adjusted, $this->period->fresh()?->getAttributes());
        // Sí crea los periodos que faltan.
        $this->assertGreaterThan(2, $this->tournament->billingPeriods()->count());
    }

    public function test_the_totals_reflect_the_adjustment(): void
    {
        $url = '/api/billing?month=2026-10&per_page=25';
        $this->getJson($url, $this->header)->assertOk()
            ->assertJsonPath('totals', ['total_amount' => 359.1, 'total_list_price' => 399, 'total_discount' => 39.9, 'count' => 1])
            ->assertJsonPath('data.0.adjustment', null)
            ->assertJsonPath('data.0.id', $this->period->id);

        $this->putJson($this->url(), $this->body(50), $this->header)->assertOk();

        $response = $this->getJson($url, $this->header)->assertOk()
            ->assertJsonPath('totals', ['total_amount' => 199.5, 'total_list_price' => 399, 'total_discount' => 199.5, 'count' => 1])
            ->assertJsonPath('data.0.adjustment.reason', 'Acuerdo con la liga')
            ->assertJsonPath('data.0.adjustment.adjusted_by.id', 1)
            ->assertJsonPath('data.0.adjustment.original.amount', 359.1);
        $this->assertIsString($response->json('data.0.adjustment.adjusted_by.name'));
        $this->assertNotNull($response->json('data.0.adjustment.adjusted_at'));

        // Sin cobro: sale del total y se filtra por su nuevo estado.
        $this->putJson($this->url(), $this->body(100), $this->header)->assertOk();
        $this->getJson("{$url}&status=no_charge", $this->header)->assertOk()
            ->assertJsonPath('totals', ['total_amount' => 0, 'total_list_price' => 399, 'total_discount' => 399, 'count' => 1]);
        $this->getJson("{$url}&sort=amount", $this->header)->assertOk()->assertJsonPath('totals.total_amount', 0);
    }

    public function test_the_tournament_detail_shows_the_adjustment(): void
    {
        $this->putJson($this->url(), $this->body(50), $this->header)->assertOk();

        $this->getJson("/api/tournaments/{$this->tournament->id}/billing", $this->header)->assertOk()
            ->assertJsonPath('periods.0.adjustment', null)
            ->assertJsonPath('periods.1.id', $this->period->id)
            ->assertJsonPath('periods.1.adjustment.reason', 'Acuerdo con la liga')
            ->assertJsonPath('total_amount_to_date', 558.6);
    }

    public function test_the_list_does_not_query_per_adjusted_period(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/billing?month=2026-10&per_page=25', $this->header)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->putJson($this->url(), $this->body(50), $this->header)->assertOk();
        $queries();
        $withOne = $queries();

        foreach (['2026-09-10', '2026-09-11'] as $start) {
            $tournament = $this->billable($start);
            $this->putJson($this->url($tournament->billingPeriods()->where('number', 2)->firstOrFail(), $tournament), $this->body(30), $this->header)->assertOk();
        }
        // La primera lectura ya no genera nada; solo se cuentan consultas de lectura.
        $queries();

        $this->assertSame($withOne, $queries());
    }

    public function test_the_league_admin_never_receives_the_adjustment(): void
    {
        [$league, $header] = $this->leagueWithAdminHeader();
        $tournament = $this->billable('2026-09-10');
        $tournament->forceFill(['league_id' => $league->id])->save();
        $leaguePlan = LeaguePlan::factory()->create(['league_id' => $league->id]);
        $tournament->forceFill(['league_plan_id' => $leaguePlan->id])->save();
        $period = $tournament->billingPeriods()->firstOrFail();
        $this->putJson($this->url($period, $tournament), $this->body(50, 'Motivo reservado al superadmin'), $this->header)->assertOk();
        $this->app['auth']->forgetGuards();

        foreach (["/api/leagues/{$league->id}/billing/upcoming", "/api/leagues/{$league->id}/plans"] as $url) {
            $content = $this->getJson($url, $header)->assertOk()->getContent();

            $this->assertStringNotContainsString('adjust', (string) $content, $url);
            $this->assertStringNotContainsString('Motivo reservado', (string) $content, $url);
            $this->assertStringNotContainsString('original', (string) $content, $url);
        }
    }

    public function test_upcoming_rows_do_not_include_the_adjustment_fields(): void
    {
        $this->getJson('/api/billing/upcoming', $this->header)->assertOk()
            ->assertJsonMissingPath('data.0.id')->assertJsonMissingPath('data.0.adjustment');
    }
}
