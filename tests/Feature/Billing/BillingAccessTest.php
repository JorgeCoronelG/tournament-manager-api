<?php

namespace Tests\Feature\Billing;

use App\Contracts\Services\SettingServiceInterface;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\TournamentGroupType;
use App\Core\Enum\TournamentStatus;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\Registration;
use App\Models\Setting;
use App\Models\Team;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Tournaments\InteractsWithTournaments;
use Tests\TestCase;

class BillingAccessTest extends TestCase
{
    use InteractsWithBilling, InteractsWithTournaments, RefreshDatabase;

    private const TODAY = '2026-10-26 10:00:00';

    private League $league;

    /** @var array<string, string> */
    private array $header;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::TODAY);
        [$this->league, $this->header] = $this->leagueWithAdminHeader();
    }

    private function url(string $path = ''): string
    {
        return "/api/leagues/{$this->league->id}{$path}";
    }

    /** Pendiente iniciado hace 20 días. */
    private function suspended(string $name = 'Deudor'): Tournament
    {
        return $this->billedTournament('2026-10-06', ['name' => $name], $this->league);
    }

    /** @return array<string, string> */
    private function superadmin(): array
    {
        $this->app['auth']->forgetGuards();

        return $this->otherUserHeader('1');
    }

    public function test_grace_ends_after_day_fourteen(): void
    {
        $day14 = $this->billedTournament('2026-10-12', [], $this->league);
        $day15 = $this->billedTournament('2026-10-11', [], $this->league);

        $this->getJson($this->url("/tournaments/{$day14->id}"), $this->header)->assertOk()
            ->assertJsonPath('billing_access', ['state' => 'grace', 'blocked_from' => '2026-10-27', 'grace_days' => 14]);
        $this->getJson($this->url("/tournaments/{$day15->id}"), $this->header)->assertOk()
            ->assertJsonPath('billing_access', ['state' => 'suspended', 'blocked_from' => '2026-10-26', 'grace_days' => 14]);
    }

    public function test_only_pending_periods_count_and_the_grace_days_come_from_settings(): void
    {
        $paid = $this->suspended();
        $this->periodOf($paid)->forceFill(['payment_status' => PaymentStatus::PAID])->save();
        $free = $this->suspended();
        $this->periodOf($free)->forceFill(['payment_status' => PaymentStatus::NO_CHARGE])->save();

        foreach ([$paid, $free] as $tournament) {
            $this->getJson($this->url("/tournaments/{$tournament->id}"), $this->header)
                ->assertJsonPath('billing_access', ['state' => 'ok', 'blocked_from' => null, 'grace_days' => 14]);
        }

        $late = $this->suspended();
        DB::table('settings')->where('key', 'billing_grace_days')->update(['value' => json_encode(30)]);
        $this->getJson($this->url("/tournaments/{$late->id}"), $this->header)->assertJsonPath('billing_access.state', 'grace');
        DB::table('settings')->delete();
        $this->getJson($this->url("/tournaments/{$late->id}"), $this->header)->assertJsonPath('billing_access.grace_days', 14);
    }

    public function test_settings_keep_their_json_type_and_have_defaults(): void
    {
        $settings = app(SettingServiceInterface::class);

        $this->assertSame(14, Setting::query()->where('key', 'billing_grace_days')->firstOrFail()->value);
        $this->assertSame(14, $settings->billingGraceDays());
        $this->assertNull($settings->billingContact());

        Setting::query()->where('key', 'billing_contact')->firstOrFail()->update(['value' => '5550000000']);
        $this->assertSame('5550000000', $settings->billingContact());

        Setting::query()->delete();
        $this->assertSame(14, $settings->billingGraceDays());
        $this->assertNull($settings->billingContact());
    }

    public function test_a_suspended_tournament_only_allows_show_billing_and_finishing(): void
    {
        $tournament = $this->suspended();
        $base = $this->url("/tournaments/{$tournament->id}");
        DB::table('settings')->where('key', 'billing_contact')->update(['value' => json_encode('5550000000')]);

        $this->getJson("{$base}/standings", $this->header)->assertForbidden()->assertExactJson(['code' => 403, 'error' => [
            'code' => 'billing_overdue',
            'message' => 'Este torneo está suspendido por pagos pendientes. Contacta a Velto para reactivarlo.',
            'tournament_id' => $tournament->id,
            'blocked_from' => '2026-10-21',
            'contact' => '5550000000',
        ]]);

        foreach (['summary', 'groups', 'matches', 'playoffs', 'schedule-config', 'registrations'] as $path) {
            $this->getJson("{$base}/{$path}", $this->header)->assertForbidden()->assertJsonPath('error.code', 'billing_overdue');
        }

        $this->putJson($base, [], $this->header)->assertJsonPath('error.code', 'billing_overdue');
        $this->deleteJson($base, [], $this->header)->assertJsonPath('error.code', 'billing_overdue');
        $this->patchJson("{$base}/status", ['status' => 'in_progress'], $this->header)->assertJsonPath('error.code', 'billing_overdue');

        $this->getJson($base, $this->header)->assertOk();
        $this->getJson("{$base}/billing", $this->header)->assertOk();
        $this->patchJson("{$base}/status", ['status' => 'finished'], $this->header)->assertOk()
            ->assertJsonPath('status', 'finished')->assertJsonPath('billing_access.state', 'suspended');
    }

    public function test_the_superadmin_is_never_blocked(): void
    {
        $this->suspended();
        $tournament = $this->suspended('Otro deudor');
        $planning = Tournament::factory()->create(['league_id' => $this->league->id, 'start_date' => '2026-11-10']);
        $header = $this->superadmin();

        $this->getJson($this->url("/tournaments/{$tournament->id}/standings"), $header)->assertOk();
        // Pasa la validación de pagos y falla por otra regla.
        $this->patchJson($this->url("/tournaments/{$planning->id}/status"), ['status' => 'in_progress'], $header)->assertUnprocessable();
    }

    public function test_any_overdue_tournament_of_the_league_blocks_activation(): void
    {
        $debtor = $this->billedTournament('2026-09-01', ['name' => 'Viejo'], $this->league);
        $debtor->forceFill(['status' => TournamentStatus::FINISHED])->save();
        $planning = Tournament::factory()->create(['league_id' => $this->league->id, 'start_date' => '2026-11-10']);
        $url = $this->url("/tournaments/{$planning->id}/status");

        $this->patchJson($url, ['status' => 'in_progress'], $this->header)->assertForbidden()
            ->assertJsonPath('error.code', 'billing_overdue')
            ->assertJsonPath('error.tournament_id', $debtor->id)
            ->assertJsonPath('error.message', 'No puedes activar torneos mientras el torneo Viejo tenga pagos pendientes vencidos. Contacta a Velto para reactivarlo.');
        // Crear, editar, ver y borrar un torneo en planeación sigue permitido.
        $this->postJson($this->url('/tournaments'), $this->payload(), $this->header)->assertCreated()->assertJsonPath('billing_access.state', 'ok');
        $this->putJson($this->url("/tournaments/{$planning->id}"), $this->payload(['name' => 'Editado']), $this->header)->assertOk();
        $this->getJson($this->url("/tournaments/{$planning->id}/registrations"), $this->header)->assertOk();
        $this->deleteJson($this->url("/tournaments/{$planning->id}"), [], $this->header)->assertNoContent();
    }

    public function test_grace_does_not_block_activation_and_other_leagues_are_not_affected(): void
    {
        $this->billedTournament('2026-10-20', [], $this->league);
        $this->billedTournament('2026-09-01');
        $planning = Tournament::factory()->create(['league_id' => $this->league->id, 'start_date' => '2026-11-10']);

        // Llega a las validaciones de la activación.
        $this->patchJson($this->url("/tournaments/{$planning->id}/status"), ['status' => 'in_progress'], $this->header)->assertUnprocessable();
        $this->getJson($this->url('/billing/access'), $this->header)->assertOk()->assertJsonPath('state', 'grace');
    }

    public function test_paying_unblocks_and_undoing_blocks_again(): void
    {
        $tournament = $this->suspended();
        $period = $this->periodOf($tournament);
        $standings = $this->url("/tournaments/{$tournament->id}/standings");
        $admin = $this->superadmin();

        $this->postJson('/api/billing/payments', ['period_ids' => [$period->id], 'paid_on' => '2026-10-26', 'method' => 'cash'], $admin)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson($standings, $this->header)->assertOk();

        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/tournaments/{$tournament->id}/billing/periods/{$period->id}/payment", [], $admin)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson($standings, $this->header)->assertForbidden();
    }

    public function test_the_league_access_summary_lists_debtors_by_blocked_date(): void
    {
        $grace = $this->billedTournament('2026-10-20', ['name' => 'Reciente'], $this->league);
        $late = $this->suspended();
        $this->billedTournament('2026-10-28', [], $this->league);

        $this->getJson($this->url('/billing/access'), $this->header)->assertOk()->assertExactJson([
            'state' => 'suspended',
            'tournaments' => [
                ['id' => $late->id, 'name' => 'Deudor', 'state' => 'suspended', 'blocked_from' => '2026-10-21'],
                ['id' => $grace->id, 'name' => 'Reciente', 'state' => 'grace', 'blocked_from' => '2026-11-04'],
            ],
            'grace_days' => 14,
            'contact' => null,
        ]);
        $this->getJson($this->url('/billing/access'), $this->superadmin())->assertOk();
        $this->app['auth']->forgetGuards();
        $other = League::factory()->create();
        $this->getJson("/api/leagues/{$other->id}/billing/access", $this->header)->assertForbidden();
    }

    public function test_lists_do_not_query_per_tournament(): void
    {
        $this->suspended();
        $count = function (string $path): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($this->url($path), $this->header)->assertOk();

            return collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'billing_periods')
                || str_contains($query['query'], 'settings'))->count();
        };
        $one = [$count('/tournaments'), $count('/billing/access')];
        $this->suspended('Dos');
        $this->suspended('Tres');

        $this->assertSame($one, [$count('/tournaments'), $count('/billing/access')]);
    }

    public function test_overdue_filter_and_fields_in_both_lists(): void
    {
        $late = $this->suspended();
        $this->billedTournament('2026-10-20', [], $this->league);
        $paid = $this->billedTournament('2026-10-02', [], $this->league);
        $this->periodOf($paid)->forceFill(['payment_status' => PaymentStatus::PAID])->save();

        $check = function (string $url, array $header): void {
            $this->getJson("{$url}?month=2026-10&sort=period", $header)->assertOk()
                ->assertJsonPath('data.*.overdue', [false, true, false])
                ->assertJsonPath('data.*.blocked_from', [null, '2026-10-21', '2026-11-04']);
        };
        $filtered = function (string $url, array $header) use ($late): void {
            $this->getJson("{$url}?month=2026-10&status=overdue", $header)->assertOk()
                ->assertJsonPath('data.*.tournament.id', [$late->id])
                ->assertJsonPath('totals.count', 1);
            $this->getJson("{$url}?month=2026-10&status=pending", $header)->assertJsonPath('totals.count', 2);
            $this->getJson("{$url}?month=2026-10&status=late", $header)->assertUnprocessable();
        };

        $check($this->url('/billing'), $this->header);
        $filtered($this->url('/billing'), $this->header);
        $admin = $this->superadmin();
        $check('/api/billing', $admin);
        $filtered('/api/billing', $admin);
    }

    public function test_the_match_routes_of_a_suspended_tournament_are_blocked(): void
    {
        $tournament = $this->suspended();
        $match = $this->matchOf($tournament);
        $base = $this->url("/matches/{$match->id}");
        $calls = fn (array $header) => [
            $this->patchJson("{$base}/schedule", [], $header),
            $this->postJson("{$base}/swap-schedule", ['with_match_id' => $match->id], $header),
            $this->getJson("{$base}/available-slots", $header),
            $this->getJson("{$base}/available-referees", $header),
        ];

        foreach ($calls($this->header) as $response) {
            $response->assertForbidden()->assertJsonPath('error.code', 'billing_overdue')
                ->assertJsonPath('error.tournament_id', $tournament->id)
                ->assertJsonPath('error.message', 'Este torneo está suspendido por pagos pendientes. Contacta a Velto para reactivarlo.');
        }

        foreach ($calls($this->superadmin()) as $response) {
            $this->assertNotSame(403, $response->status());
        }
    }

    public function test_a_match_of_another_league_is_still_not_found(): void
    {
        $foreign = $this->billedTournament('2026-09-01');
        $match = $this->matchOf($foreign);

        $this->getJson($this->url("/matches/{$match->id}/available-slots"), $this->header)->assertNotFound();
    }

    public function test_banning_a_team_of_a_suspended_tournament_is_blocked(): void
    {
        $tournament = $this->suspended();
        $team = Team::factory()->create(['league_id' => $this->league->id]);
        Registration::factory()->create(['tournament_id' => $tournament->id, 'team_id' => $team->id]);
        $url = $this->url("/teams/{$team->id}");
        $body = ['status' => 'banned', 'reason' => 'Agresión al árbitro'];

        $this->getJson("{$url}/ban/preview", $this->header)->assertForbidden()->assertJsonPath('error.code', 'billing_overdue');
        $this->patchJson("{$url}/status", $body, $this->header)->assertForbidden()->assertJsonPath('error.code', 'billing_overdue');
        $this->assertSame('active', $team->refresh()->status->value);
        // La ficha del equipo sigue disponible.
        $this->getJson($url, $this->header)->assertOk();

        $admin = $this->superadmin();
        $this->getJson("{$url}/ban/preview", $admin)->assertOk();
        $this->patchJson("{$url}/status", $body, $admin)->assertOk();
    }

    public function test_history_includes_the_billing_access(): void
    {
        $debtor = $this->suspended();
        $debtor->forceFill(['status' => TournamentStatus::FINISHED])->save();

        $this->getJson($this->url('/tournaments/history'), $this->header)->assertOk()
            ->assertJsonPath('data.0.billing_access', ['state' => 'suspended', 'blocked_from' => '2026-10-21', 'grace_days' => 14]);

        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($this->url('/tournaments/history'), $this->header)->assertOk();

            return collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'billing_periods')
                || str_contains($query['query'], 'settings'))->count();
        };
        $one = $count();
        $this->suspended('Dos')->forceFill(['status' => TournamentStatus::FINISHED])->save();

        $this->assertSame($one, $count());
    }

    public function test_league_screens_stay_open_with_a_suspended_tournament(): void
    {
        $this->suspended();

        foreach (['/dashboard/summary', '/plans', '/limits', '/billing?month=2026-10', '/billing/upcoming', '/billing/tournaments', '/agenda', '/agenda/unscheduled', '/tournaments', '/tournaments/history/years', '/players', '/teams', '/fields', '/referees'] as $path) {
            $this->getJson($this->url($path), $this->header)->assertOk();
        }
    }

    public function test_both_tournament_details_show_the_standing_of_each_saved_period(): void
    {
        // Cuatro periodos guardados: sin cobro, pagado, vencido y en gracia.
        $tournament = $this->billedTournament('2026-07-20', [], $this->league);
        $this->periodOf($tournament, 1)->forceFill(['payment_status' => PaymentStatus::NO_CHARGE])->save();
        $this->periodOf($tournament, 2)->forceFill([
            'payment_status' => PaymentStatus::PAID, 'paid_on' => '2026-08-21', 'payment_method' => 'cash', 'payment_note' => 'Reservada',
        ])->save();
        $access = ['state' => 'suspended', 'blocked_from' => '2026-10-05', 'grace_days' => 14];
        $check = fn (string $url, array $header) => $this->getJson($url, $header)->assertOk()
            ->assertJsonPath('billing_access', $access)
            ->assertJsonPath('periods.0.overdue', false)->assertJsonPath('periods.0.blocked_from', null)
            ->assertJsonPath('periods.1.overdue', false)->assertJsonPath('periods.1.blocked_from', null)
            ->assertJsonPath('periods.2.overdue', true)->assertJsonPath('periods.2.blocked_from', '2026-10-05')
            ->assertJsonPath('periods.3.overdue', false)->assertJsonPath('periods.3.blocked_from', '2026-11-04');

        $league = $check($this->url("/tournaments/{$tournament->id}/billing"), $this->header);
        $this->assertArrayNotHasKey('overdue', $league->json('next_period'));

        foreach (['payment', 'adjustment', 'Reservada', 'method', 'reason'] as $hidden) {
            $this->assertStringNotContainsString($hidden === 'payment' ? '"payment":' : $hidden, (string) $league->getContent());
        }

        $admin = $check("/api/tournaments/{$tournament->id}/billing", $this->superadmin());
        $this->assertArrayNotHasKey('overdue', $admin->json('periods.4'));
    }

    public function test_only_the_league_tournament_routes_use_the_billing_middleware(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            if (in_array('tournament.billing', $route->gatherMiddleware(), true)) {
                $this->assertStringStartsWith('api/leagues/{league}/', $route->uri());
            }
        }
    }

    private function matchOf(Tournament $tournament): GameMatch
    {
        $group = $tournament->groups()->forceCreate(['name' => 'Único', 'type' => TournamentGroupType::REGULAR_STAGE]);
        $registration = fn () => Registration::factory()->create(['tournament_id' => $tournament->id, 'group_id' => $group->id])->id;
        $match = new GameMatch;
        $match->forceFill([
            'tournament_id' => $tournament->id, 'group_id' => $group->id, 'home_registration_id' => $registration(),
            'away_registration_id' => $registration(), 'phase' => 'regular_stage', 'matchday' => 1, 'round_number' => 1,
            'status' => MatchStatus::SCHEDULED,
        ])->save();

        return $match;
    }
}
