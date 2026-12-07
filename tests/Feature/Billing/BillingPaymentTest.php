<?php

namespace Tests\Feature\Billing;

use App\Core\Enum\DiscountDuration;
use App\Core\Enum\Message;
use App\Models\BillingPeriod;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Tournaments\InteractsWithTournaments;
use Tests\TestCase;

class BillingPaymentTest extends TestCase
{
    use InteractsWithBilling, InteractsWithTournaments, RefreshDatabase;

    /** @var array<string, string> */
    private array $header;

    private Tournament $tournament;

    private BillingPeriod $first;

    private BillingPeriod $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->header = $this->otherUserHeader('1');
        $this->tournament = $this->billedTournament('2026-09-10');
        $this->first = $this->periodOf($this->tournament, 1);
        $this->second = $this->periodOf($this->tournament, 2);
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function body(array $ids, array $overrides = []): array
    {
        return $overrides + ['period_ids' => $ids, 'paid_on' => '2026-10-20', 'method' => 'transfer', 'note' => '  Referencia 123  '];
    }

    private function undoUrl(?BillingPeriod $period = null, ?Tournament $tournament = null): string
    {
        return '/api/tournaments/'.($tournament ?? $this->tournament)->id.'/billing/periods/'.($period ?? $this->first)->id.'/payment';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return array_values(BillingPeriod::query()->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_marks_one_period_as_paid(): void
    {
        $response = $this->postJson('/api/billing/payments', $this->body([$this->first->id]), $this->header)->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $this->first->id)
            ->assertJsonPath('0.payment_status', 'paid')
            ->assertJsonPath('0.amount', 399)
            ->assertJsonPath('0.payment.paid_on', '2026-10-20')
            ->assertJsonPath('0.payment.method', 'transfer')
            ->assertJsonPath('0.payment.note', 'Referencia 123')
            ->assertJsonPath('0.payment.paid_by.id', 1);
        $this->assertNotNull($response->json('0.payment.paid_at'));

        $this->assertDatabaseHas('billing_periods', [
            'id' => $this->first->id, 'payment_status' => 'paid', 'payment_method' => 'transfer',
            'payment_note' => 'Referencia 123', 'paid_by' => 1, 'paid_at' => '2026-10-26 10:00:00',
        ]);
        $this->assertSame('2026-10-20', $this->first->fresh()?->paid_on?->toDateString());
        $this->assertDatabaseHas('billing_periods', ['id' => $this->second->id, 'payment_status' => 'pending']);
    }

    public function test_marks_several_periods_of_different_leagues_at_once(): void
    {
        $other = $this->periodOf($this->billedTournament('2026-10-01'));
        $ids = [$this->first->id, $this->second->id, $other->id];

        // Hoy es válido y la nota es opcional.
        $this->postJson('/api/billing/payments', ['period_ids' => $ids, 'paid_on' => '2026-10-26', 'method' => 'cash'], $this->header)
            ->assertOk()->assertJsonCount(3)->assertJsonPath('2.payment.note', null);

        $this->assertSame(3, BillingPeriod::query()->where('payment_status', 'paid')->count());
    }

    public function test_nothing_is_marked_if_one_period_is_not_pending(): void
    {
        $free = $this->periodOf($this->billedTournament('2026-10-01', [
            'discount_name' => 'Gratis', 'discount_percentage' => 100, 'discount_duration_type' => DiscountDuration::WHOLE_TOURNAMENT,
        ]));
        $this->postJson('/api/billing/payments', $this->body([$this->second->id]), $this->header)->assertOk();
        $before = $this->rows();

        foreach ([$this->second->id, $free->id, 999999] as $invalid) {
            $this->postJson('/api/billing/payments', $this->body([$this->first->id, $invalid]), $this->header)
                ->assertUnprocessable()
                ->assertJsonPath('error', ['message' => Message::BILLING_PAYMENT_PERIODS_NOT_PENDING, 'invalid_period_ids' => [$invalid]]);
        }

        $this->postJson('/api/billing/payments', $this->body([$this->second->id, $free->id, 999999]), $this->header)
            ->assertUnprocessable()->assertJsonPath('error.invalid_period_ids', [$this->second->id, $free->id, 999999]);
        $this->assertSame($before, $this->rows());
    }

    public function test_validates_the_payment(): void
    {
        $id = $this->first->id;
        $cases = [
            'period_ids' => [null, [], range(1, 51), 'abc'],
            'paid_on' => [null, '2026-10-27', '20/10/2026', 'ayer'],
            'method' => [null, 'card', 'CASH'],
            'note' => [str_repeat('a', 501)],
        ];

        foreach ($cases as $field => $values) {
            foreach ($values as $value) {
                $this->postJson('/api/billing/payments', [$field => $value] + $this->body([$id]), $this->header)
                    ->assertUnprocessable()->assertJsonStructure(['error' => [$field]]);
            }
        }

        foreach ([[$id, $id], ['x']] as $ids) {
            $this->postJson('/api/billing/payments', $this->body($ids), $this->header)->assertUnprocessable();
        }

        $this->assertDatabaseMissing('billing_periods', ['payment_status' => 'paid']);
        // 50 ids sí pasan la validación; los inexistentes los reporta el servicio.
        $this->postJson('/api/billing/payments', $this->body(range(1000, 1049)), $this->header)
            ->assertUnprocessable()->assertJsonCount(50, 'error.invalid_period_ids');
    }

    public function test_undoing_a_payment_leaves_it_pending_and_adjustable(): void
    {
        $adjustment = "/api/tournaments/{$this->tournament->id}/billing/periods/{$this->first->id}/adjustment";
        $body = ['percentage' => 50, 'reason' => 'Acuerdo con la liga'];
        $this->putJson($adjustment, $body, $this->header)->assertOk();
        $this->postJson('/api/billing/payments', $this->body([$this->first->id]), $this->header)->assertOk()->assertJsonPath('0.amount', 199.5);

        // Pagado: ni ajustar ni quitar el ajuste.
        $this->putJson($adjustment, $body, $this->header)->assertUnprocessable()->assertJsonPath('error', Message::BILLING_PERIOD_PAID_NOT_ADJUSTABLE);
        $this->deleteJson($adjustment, [], $this->header)->assertUnprocessable()->assertJsonPath('error', Message::BILLING_PERIOD_PAID_NOT_ADJUSTABLE);

        $this->deleteJson($this->undoUrl(), [], $this->header)->assertOk()
            ->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('payment', null)
            ->assertJsonPath('amount', 199.5)
            ->assertJsonPath('adjustment.reason', 'Acuerdo con la liga');
        $this->assertDatabaseHas('billing_periods', [
            'id' => $this->first->id, 'payment_status' => 'pending', 'paid_on' => null, 'payment_method' => null,
            'payment_note' => null, 'paid_at' => null, 'paid_by' => null,
        ]);

        $this->putJson($adjustment, ['percentage' => 25] + $body, $this->header)->assertOk();
        $this->deleteJson($adjustment, [], $this->header)->assertOk()->assertJsonPath('amount', 399);
    }

    public function test_only_a_paid_period_can_be_undone(): void
    {
        $this->deleteJson($this->undoUrl(), [], $this->header)->assertUnprocessable()->assertJsonPath('error', Message::BILLING_PERIOD_NOT_PAID);
    }

    public function test_the_payment_of_another_tournament_is_not_found(): void
    {
        $other = $this->billedTournament('2026-10-01');
        $foreign = $this->periodOf($other);
        $this->postJson('/api/billing/payments', $this->body([$foreign->id]), $this->header)->assertOk();

        $this->deleteJson($this->undoUrl($foreign), [], $this->header)->assertNotFound();
        $this->assertDatabaseHas('billing_periods', ['id' => $foreign->id, 'payment_status' => 'paid']);
    }

    public function test_only_the_superadmin_manages_payments(): void
    {
        [$league, $header] = $this->leagueWithAdminHeader();
        $own = $this->billedTournament('2026-10-01', league: $league);

        $this->postJson('/api/billing/payments', $this->body([$this->periodOf($own)->id]), $header)->assertForbidden();
        $this->deleteJson($this->undoUrl($this->periodOf($own), $own), [], $header)->assertForbidden();
        $this->assertDatabaseMissing('billing_periods', ['payment_status' => 'paid']);
    }

    public function test_the_superadmin_lists_show_the_payment_without_querying_per_period(): void
    {
        $url = '/api/billing?month=2026-10&per_page=25';
        $queries = function () use ($url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url, $this->header)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->postJson('/api/billing/payments', $this->body([$this->second->id]), $this->header)->assertOk();
        $queries();
        $withOne = $queries();
        $more = [$this->periodOf($this->billedTournament('2026-10-01'))->id, $this->periodOf($this->billedTournament('2026-10-02'))->id];
        $this->postJson('/api/billing/payments', $this->body($more), $this->header)->assertOk();
        $queries();

        $this->assertSame($withOne, $queries());
        $this->getJson("{$url}&status=paid", $this->header)->assertOk()->assertJsonPath('totals.count', 3)->assertJsonPath('data.0.payment.method', 'transfer');
        $this->getJson("/api/tournaments/{$this->tournament->id}/billing", $this->header)->assertOk()
            ->assertJsonPath('periods.0.payment', null)->assertJsonPath('periods.1.payment.paid_on', '2026-10-20');
    }
}
