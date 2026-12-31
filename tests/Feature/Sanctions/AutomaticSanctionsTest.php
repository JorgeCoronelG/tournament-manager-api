<?php

namespace Tests\Feature\Sanctions;

use App\Contracts\Services\MatchOutcomeServiceInterface;
use App\Core\Enum\SanctionOrigin;
use App\Models\GameMatch;
use App\Models\Sanction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AutomaticSanctionsTest extends TestCase
{
    use InteractsWithSanctions, RefreshDatabase;

    /**
     * @return array<string, array{0: list<string>, 1: string|null}>
     */
    public static function redCases(): array
    {
        return [
            'roja directa' => [['red_card'], 'Roja directa'],
            'doble amarilla sin evento de roja' => [['yellow_card', 'yellow_card'], 'Doble amarilla'],
            'doble amarilla con evento de roja' => [['yellow_card', 'yellow_card', 'red_card'], 'Doble amarilla'],
            'amarilla y roja directa' => [['yellow_card', 'red_card'], 'Roja directa'],
            'una amarilla' => [['yellow_card'], null],
        ];
    }

    /**
     * @param  list<string>  $cards
     */
    #[DataProvider('redCases')]
    public function test_a_red_card_suspends_one_match(array $cards, ?string $reason): void
    {
        $this->world();
        $match = $this->playedWith('2026-11-01 10:00:00', ...$cards);

        if ($reason === null) {
            $this->assertDatabaseEmpty('sanctions');

            return;
        }

        $this->assertDatabaseCount('sanctions', 1);
        $this->assertDatabaseHas('sanctions', [
            'player_id' => $this->player->id, 'registration_id' => $this->home->id, 'match_id' => $match->id, 'origin' => 'red_card',
            'duration_type' => 'matches', 'suspension_matches' => 1, 'status' => 'active', 'reason' => $reason, 'created_by_user_id' => null,
        ]);
        $this->assertSame(['active:0'], $this->states());
    }

    public function test_the_same_sync_twice_and_a_corrected_score_do_not_duplicate(): void
    {
        $this->world(1);
        $match = $this->match('2026-10-26 08:00:00');
        $header = $this->refereeOf($match);
        $payload = $this->payload([['yellow_card', false], ['red_card', false]], ['home_score' => 1, 'away_score' => 0]);

        $this->postJson("/api/referee/matches/{$match->id}/sync", $payload, $header)->assertOk()->assertJsonPath('result.status', 'saved');
        $this->postJson("/api/referee/matches/{$match->id}/sync", $payload, $header)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->play($match, true);

        // La roja y la amarilla (límite 1): la segunda espera.
        $this->assertSame(['active:0', 'waiting:0'], $this->states());
        $this->assertSame(['Roja directa', '1 amarilla'], Sanction::query()->orderBy('id')->pluck('reason')->all());
    }

    public function test_cards_that_arrive_after_the_admin_captured_the_score(): void
    {
        $this->world();
        $match = $this->match('2026-10-26 08:00:00');
        $header = $this->refereeOf($match);
        $this->app['auth']->forgetGuards();
        $this->play($match, true);
        $this->assertDatabaseEmpty('sanctions');

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/referee/matches/{$match->id}/sync", $this->payload([['red_card', false]]), $header)->assertOk();
        $this->assertSame(['active:0'], $this->states());
    }

    public function test_cards_of_a_match_without_result_wait_for_it(): void
    {
        $this->world();
        $match = $this->match('2026-10-26 08:00:00');
        $header = $this->refereeOf($match);

        $this->postJson("/api/referee/matches/{$match->id}/sync", $this->payload([['red_card', false]]), $header)->assertOk();
        $this->assertDatabaseEmpty('sanctions');
    }

    public function test_voiding_the_card_lifts_the_sanction_and_validating_it_again_restores_it(): void
    {
        $this->world();
        $match = $this->match('2026-10-26 08:00:00');
        $header = $this->refereeOf($match);
        $payload = $this->payload([['red_card', false]], ['home_score' => 1, 'away_score' => 0]);
        $url = "/api/referee/matches/{$match->id}/sync";
        $this->postJson($url, $payload, $header)->assertOk();
        $id = Sanction::query()->firstOrFail()->id;

        $payload['events'][0]['is_voided'] = true;
        $this->postJson($url, $payload, $header)->assertOk();
        $this->assertDatabaseHas('sanctions', ['id' => $id, 'status' => 'lifted', 'lift_reason' => 'Se corrigió la tarjeta', 'lifted_by_user_id' => null]);

        $payload['events'][0]['is_voided'] = false;
        $this->postJson($url, $payload, $header)->assertOk();
        $this->assertDatabaseCount('sanctions', 1);
        $this->assertDatabaseHas('sanctions', ['id' => $id, 'status' => 'active', 'lift_reason' => null, 'closed_at' => null]);
    }

    public function test_one_lifted_by_the_admin_is_not_created_again(): void
    {
        $this->world();
        $match = $this->playedWith('2026-11-01 10:00:00', 'red_card');
        $this->lift(Sanction::query()->firstOrFail()->id)->assertOk();

        $this->play($match);
        $this->clear($match);
        $this->play($match);

        $this->assertSame(['lifted:0'], $this->states());
    }

    public function test_yellow_cards_add_up_to_the_limit_and_start_over(): void
    {
        $this->world(3);
        $this->playedWith('2026-11-01 10:00:00', 'yellow_card');
        // No consecutivas.
        $this->playedWith('2026-11-08 10:00:00');
        $this->playedWith('2026-11-15 10:00:00', 'yellow_card');
        $this->assertDatabaseEmpty('sanctions');

        $third = $this->playedWith('2026-11-22 10:00:00', 'yellow_card');
        $this->assertDatabaseHas('sanctions', ['match_id' => $third->id, 'origin' => 'yellow_cards', 'reason' => '3 amarillas', 'suspension_matches' => 1]);

        $this->playedWith('2026-11-29 10:00:00');
        $this->playedWith('2026-12-06 10:00:00', 'yellow_card');
        $this->playedWith('2026-12-13 10:00:00', 'yellow_card');
        $this->assertSame(['completed:1'], $this->states());

        $this->playedWith('2026-12-20 10:00:00', 'yellow_card');
        $this->assertSame(['completed:1', 'active:0'], $this->states());
    }

    public function test_a_double_yellow_does_not_add_up_but_a_yellow_with_a_direct_red_does(): void
    {
        $this->world(2);
        $this->playedWith('2026-11-01 10:00:00', 'yellow_card', 'yellow_card', 'red_card');
        $this->playedWith('2026-11-08 10:00:00', 'yellow_card');
        $this->assertSame(0, Sanction::query()->where('origin', SanctionOrigin::YELLOW_CARDS)->count());

        $this->playedWith('2026-11-15 10:00:00', 'yellow_card', 'red_card');
        $this->assertSame(1, Sanction::query()->where('origin', SanctionOrigin::YELLOW_CARDS)->count());
    }

    public function test_without_a_limit_yellow_cards_never_suspend(): void
    {
        $this->world(null);

        foreach (range(1, 6) as $day) {
            $this->playedWith("2026-11-0{$day} 10:00:00", 'yellow_card');
        }

        $this->assertDatabaseEmpty('sanctions');
    }

    public function test_the_count_starts_over_in_the_playoffs(): void
    {
        $this->world(2);
        $this->playedWith('2026-11-01 10:00:00', 'yellow_card');
        $semifinal = $this->match('2026-11-08 10:00:00', ['phase' => 'semifinal']);
        $this->card($semifinal, 'yellow_card');
        $this->markPlayed($semifinal);
        $this->assertDatabaseEmpty('sanctions');

        $final = $this->match('2026-11-15 10:00:00', ['phase' => 'final']);
        $this->card($final, 'yellow_card');
        $this->markPlayed($final);
        $this->assertDatabaseHas('sanctions', ['match_id' => $final->id, 'auto_key' => "yellow:{$this->tournament->id}:{$this->player->id}:playoffs:1"]);
    }

    public function test_voiding_a_yellow_of_an_earlier_match_lifts_the_accumulated_one(): void
    {
        $this->world(2);
        $first = $this->match('2026-11-01 10:00:00');
        $card = $this->card($first, 'yellow_card');
        $this->play($first);
        $this->playedWith('2026-11-08 10:00:00', 'yellow_card');
        $this->assertSame(['active:0'], $this->states());

        $card->forceFill(['is_voided' => true])->save();
        $this->play($first);
        $this->assertSame(['lifted:0'], $this->states());
    }

    public function test_a_cleared_result_keeps_its_sanctions_and_capturing_it_again_does_not_duplicate(): void
    {
        $this->world(2);
        $first = $this->playedWith('2026-11-01 10:00:00', 'yellow_card');
        $origin = $this->playedWith('2026-11-08 10:00:00', 'yellow_card', 'red_card');
        $this->assertSame(['active:0', 'waiting:0'], $this->states());

        $this->clear($origin);
        // Puede jugar la repetición del partido que originó la sanción.
        $this->assertSame('eligible', $this->eligibility($origin));
        $this->play($origin);
        $this->assertSame(['active:0', 'waiting:0'], $this->states());

        // Con otro partido anulado tampoco se pierde la acumulada al guardar uno distinto.
        $this->clear($first);
        $this->play($origin);
        $this->assertSame(['active:0', 'waiting:0'], $this->states());
    }

    public function test_matches_played_before_the_release_do_not_generate_sanctions_until_replayed(): void
    {
        $this->world(1);
        $match = $this->match('2026-10-20 10:00:00', ['status' => 'played', 'home_score' => 1, 'away_score' => 0, 'generates_sanctions' => false]);
        $this->card($match, 'red_card');
        $this->play($match, true);
        $this->assertDatabaseEmpty('sanctions');

        $this->clear($match);
        $this->play($match, true);
        $this->assertSame(['active:0'], $this->states());
    }

    private function markPlayed(GameMatch $match): void
    {
        $this->travelTo($match->match_datetime);
        app(MatchOutcomeServiceInterface::class)->setResult($match, 1, 0);
    }

    /**
     * @param  list<array{0: string, 1: bool}>  $cards
     * @param  array<string, int>|null  $result
     * @return array<string, mixed>
     */
    private function payload(array $cards, ?array $result = null): array
    {
        return [
            'scans' => [],
            'events' => array_map(fn (array $card) => [
                'client_uuid' => (string) Str::uuid(), 'registration_id' => $this->home->id, 'player_id' => $this->player->id,
                'type' => $card[0], 'minute' => 20, 'recorded_at' => now()->toIso8601String(), 'is_voided' => $card[1],
            ], $cards),
            'result' => $result,
        ];
    }
}
