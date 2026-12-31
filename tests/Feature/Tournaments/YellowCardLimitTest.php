<?php

namespace Tests\Feature\Tournaments;

use App\Core\Enum\Message;
use App\Core\Enum\TournamentStatus;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Registrations\InteractsWithRegistrations;
use Tests\TestCase;

class YellowCardLimitTest extends TestCase
{
    use InteractsWithRegistrations, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(Tournament $tournament, array $extra = []): array
    {
        return $extra + ['name' => $tournament->name, 'gender' => $tournament->gender->value, 'start_date' => $tournament->start_date->format('Y-m-d')];
    }

    public function test_is_saved_on_creation_and_is_empty_by_default(): void
    {
        [$league, $header] = $this->leagueWithAdminHeader();
        $url = "/api/leagues/{$league->id}/tournaments";
        $body = ['gender' => 'mixed', 'start_date' => '2026-12-01'];

        $this->postJson($url, $body + ['name' => 'Con límite', 'yellow_card_limit' => 5], $header)->assertCreated()->assertJsonPath('yellow_card_limit', 5);
        $this->postJson($url, $body + ['name' => 'Sin límite'], $header)->assertCreated()->assertJsonPath('yellow_card_limit', null);

        foreach ([0, 51, 'abc'] as $value) {
            $this->postJson($url, $body + ['name' => 'Otro', 'yellow_card_limit' => $value], $header)->assertStatus(422)->assertJsonStructure(['error' => ['yellow_card_limit']]);
        }
    }

    public function test_in_planning_it_can_change_and_be_emptied_and_is_kept_if_omitted(): void
    {
        [$league, $tournament, $header] = $this->tournamentWithAdminHeader();
        $url = "/api/leagues/{$league->id}/tournaments/{$tournament->id}";

        $this->putJson($url, $this->payload($tournament, ['yellow_card_limit' => 4]), $header)->assertOk()->assertJsonPath('yellow_card_limit', 4);
        $this->putJson($url, $this->payload($tournament), $header)->assertOk()->assertJsonPath('yellow_card_limit', 4);
        $this->putJson($url, $this->payload($tournament, ['yellow_card_limit' => null]), $header)->assertOk()->assertJsonPath('yellow_card_limit', null);
    }

    public function test_after_starting_a_different_value_is_rejected_and_the_same_is_ignored(): void
    {
        [$league, $tournament, $header] = $this->tournamentWithAdminHeader();
        $url = "/api/leagues/{$league->id}/tournaments/{$tournament->id}";

        foreach ([TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS] as $status) {
            $tournament->forceFill(['status' => $status, 'yellow_card_limit' => 5])->save();

            foreach ([4, null] as $value) {
                $this->putJson($url, $this->payload($tournament, ['yellow_card_limit' => $value]), $header)->assertStatus(422)
                    ->assertJsonPath('error', Message::TOURNAMENT_CONFIG_PLANNING_ONLY);
            }

            $this->putJson($url, $this->payload($tournament, ['yellow_card_limit' => 5]), $header)->assertOk()->assertJsonPath('yellow_card_limit', 5);
            $this->putJson($url, $this->payload($tournament), $header)->assertOk()->assertJsonPath('yellow_card_limit', 5);
        }
    }
}
