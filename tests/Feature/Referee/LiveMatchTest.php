<?php

namespace Tests\Feature\Referee;

use App\Contracts\Repositories\MatchRepositoryInterface;
use App\Core\Enum\LeagueRefereeStatus;
use App\Core\Enum\Role as RoleEnum;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\GameMatch;
use App\Models\LeagueReferee;
use App\Models\Player;
use App\Models\PushToken;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Rosters\InteractsWithRosters;
use Tests\TestCase;

/**
 * Partido en vivo: el reloj que manda el árbitro, el marcador parcial en Inicio y los avisos a los dos equipos.
 */
class LiveMatchTest extends TestCase
{
    use InteractsWithRosters, RefreshDatabase;

    private GameMatch $match;

    private User $referee;

    private Registration $home;

    private Registration $away;

    private Player $homePlayer;

    private Player $awayPlayer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([ExpoPushChannel::ENDPOINT => Http::response(['data' => []])]);
        $this->travelTo(now()->setTime(10, 0));

        $tournament = $this->mixedTournament(['status' => TournamentStatus::IN_PROGRESS]);
        [$this->home] = $this->registrationWithManager($tournament);
        [$this->away] = $this->registrationWithManager($tournament);
        Team::query()->whereKey($this->home->team_id)->update(['name' => 'Halcones']);
        Team::query()->whereKey($this->away->team_id)->update(['name' => 'Toros']);

        $this->referee = User::factory()->create(['user_code' => Str::upper(Str::random(8)), 'email_verified_at' => now()]);
        $this->referee->roles()->attach($this->createRole(RoleEnum::REFEREE));
        LeagueReferee::factory()->create(['league_id' => $tournament->league_id, 'user_id' => $this->referee->id, 'status' => LeagueRefereeStatus::ACTIVE]);

        $this->homePlayer = $this->playerWithPhone($this->home, 'Hugo', 'local');
        $this->awayPlayer = $this->playerWithPhone($this->away, 'Ana', 'visita');

        $this->match = new GameMatch;
        $this->match->forceFill([
            'tournament_id' => $tournament->id,
            'home_registration_id' => $this->home->id,
            'away_registration_id' => $this->away->id,
            'referee_user_id' => $this->referee->id,
            'phase' => 'regular_stage',
            'matchday' => 1,
            'match_datetime' => now(),
            'status' => 'scheduled',
        ])->save();
    }

    private function playerWithPhone(Registration $registration, string $name, string $phone, RosterStatus $status = RosterStatus::ACTIVE): Player
    {
        $player = $this->player();
        $player->user?->forceFill(['first_name' => $name, 'last_name' => 'Prueba'])->save();
        $this->rosterRow($registration, $player, $status, random_int(1, 90));
        $this->phone((int) $player->user_id, $phone);

        return $player;
    }

    private function phone(int $userId, string $name): void
    {
        PushToken::query()->create(['user_id' => $userId, 'token' => "ExponentPushToken[{$name}]"]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sync(array $payload): void
    {
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/referee/matches/{$this->match->id}/sync", $payload, $this->authHeader($this->referee->createToken('t')->plainTextToken))
            ->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function live(string $period = 'first_half'): array
    {
        return ['started_at' => now()->toIso8601String(), 'period' => $period];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function event(string $type, Registration $registration, Player $player, int $minute = 5, array $extra = []): array
    {
        return [
            'client_uuid' => (string) Str::uuid(), 'registration_id' => $registration->id, 'player_id' => $player->id, 'type' => $type,
            'minute' => $minute, 'period' => 'first_half', 'recorded_at' => now()->toIso8601String(), ...$extra,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pushes(): array
    {
        $messages = [];

        foreach (Http::recorded() as [$request]) {
            assert($request instanceof Request);
            array_push($messages, ...$request->data());
        }

        return $messages;
    }

    /**
     * @return list<string>
     */
    private function pushTypes(): array
    {
        return array_values(array_unique(array_map(fn (array $push) => $push['data']['type'], $this->pushes())));
    }

    private function feed(string $path): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $user = $this->homePlayer->user;
        assert($user !== null);

        return $this->getJson($path, $this->authHeader($user->createToken('t')->plainTextToken))->assertOk();
    }

    public function test_the_match_is_live_with_its_partial_score_until_the_result(): void
    {
        $detail = "/api/feed/matches/{$this->match->id}";
        $this->feed($detail)->assertJsonPath('live', null);

        $this->sync(['live' => $this->live()]);
        $this->feed($detail)
            ->assertJsonPath('status', 'scheduled')
            ->assertJsonPath('live.period', 'first_half')
            ->assertJsonPath('live.home_score', 0);

        $goal = $this->event('goal', $this->home, $this->homePlayer);
        $this->sync(['live' => $this->live('second_half'), 'events' => [
            $goal,
            $this->event('own_goal', $this->home, $this->homePlayer, 2, ['period' => 'second_half']),
            $this->event('yellow_card', $this->away, $this->awayPlayer, 3),
        ]]);
        $this->feed($detail)
            ->assertJsonPath('live.period', 'second_half')
            ->assertJsonPath('live.home_score', 1)
            ->assertJsonPath('live.away_score', 1)
            ->assertJsonPath('home_score', null)
            // El minuto 2 del segundo tiempo va después del minuto 5 del primero.
            ->assertJsonPath('events.2.type', 'own_goal')
            ->assertJsonPath('events.2.period', 'second_half');
        $this->feed('/api/feed/week?start='.now()->toDateString())->assertJsonPath('matches.0.live.home_score', 1);

        // Anular el gol lo quita del marcador.
        $this->sync(['events' => [[...$goal, 'is_voided' => true]]]);
        $this->feed($detail)->assertJsonPath('live.home_score', 0);

        $this->sync(['result' => ['home_score' => 0, 'away_score' => 1]]);
        $this->feed($detail)->assertJsonPath('live', null)->assertJsonPath('status', 'played')->assertJsonPath('away_score', 1);

        // Si el encargado anula el resultado, vuelve a estar por jugarse, no en vivo.
        $this->app->make(MatchRepositoryInterface::class)->setResult($this->match->refresh(), null, null);
        $this->feed($detail)->assertJsonPath('live', null)->assertJsonPath('status', 'scheduled');
    }

    public function test_a_match_that_was_never_closed_stops_being_live(): void
    {
        $this->sync(['live' => $this->live()]);
        $this->travel(7)->hours();

        $this->feed("/api/feed/matches/{$this->match->id}")->assertJsonPath('live', null);
    }

    public function test_both_teams_are_notified_once_and_the_referee_is_not(): void
    {
        $manager = Team::query()->findOrFail($this->away->team_id)->manager_user_id;
        $this->phone((int) $manager, 'delegado');
        $this->phone($this->referee->id, 'arbitro');
        $this->playerWithPhone($this->home, 'Beto', 'baja', RosterStatus::REMOVED);
        $live = $this->live();

        $this->sync(['live' => $live]);
        $pushes = $this->pushes();
        $this->assertEqualsCanonicalizing(
            ['ExponentPushToken[local]', 'ExponentPushToken[visita]', 'ExponentPushToken[delegado]'],
            array_column($pushes, 'to')
        );
        $this->assertSame('Empezó el partido', $pushes[0]['title']);
        $this->assertSame('Halcones vs Toros', $pushes[0]['body']);
        $this->assertSame(['type' => 'match_started', 'match_id' => $this->match->id], $pushes[0]['data']);

        // El mismo envío otra vez (se perdió la respuesta) y el cambio de tiempo no avisan de nuevo.
        $this->sync(['live' => $live]);
        $this->sync(['live' => [...$live, 'period' => 'halftime']]);
        $this->assertCount(3, $this->pushes());

        $goal = $this->event('own_goal', $this->away, $this->awayPlayer);
        $this->sync(['events' => [$goal]]);
        $this->sync(['events' => [$goal]]);
        $pushes = $this->pushes();
        $this->assertCount(6, $pushes);
        $this->assertSame('Gol de Halcones', $pushes[5]['title']);
        $this->assertSame('Autogol de Ana Prueba. Halcones 1 - 0 Toros', $pushes[5]['body']);

        $this->sync(['events' => [$this->event('red_card', $this->away, $this->awayPlayer), $this->event('yellow_card', $this->home, $this->homePlayer)]]);
        $pushes = $this->pushes();
        $this->assertCount(9, $pushes);
        $this->assertSame('Tarjeta roja para Toros', $pushes[8]['title']);

        $this->sync(['result' => ['home_score' => 1, 'away_score' => 0]]);
        $this->sync(['result' => ['home_score' => 1, 'away_score' => 0]]);
        $pushes = $this->pushes();
        $this->assertCount(12, $pushes);
        $this->assertSame('Terminó el partido', $pushes[11]['title']);
        $this->assertSame('Halcones 1 - 0 Toros', $pushes[11]['body']);
    }

    public function test_what_arrives_late_does_not_flood_the_phones(): void
    {
        // Sin señal en la cancha: el inicio y un gol viejos llegan junto con un gol reciente.
        $live = $this->live();
        $old = $this->event('goal', $this->home, $this->homePlayer);
        $this->travel(40)->minutes();
        $this->sync(['live' => $live, 'events' => [
            $old,
            $this->event('goal', $this->home, $this->homePlayer, 38),
            $this->event('goal', $this->away, $this->awayPlayer, 39),
        ]]);

        $this->assertSame(['match_goal'], $this->pushTypes());
        $this->assertCount(2, $this->pushes());
        $this->assertSame('Ana Prueba. Halcones 2 - 1 Toros', $this->pushes()[0]['body']);
    }

    public function test_a_whole_match_sent_at_the_end_only_announces_the_result(): void
    {
        $this->sync([
            'live' => $this->live('second_half'),
            'events' => [$this->event('goal', $this->home, $this->homePlayer), $this->event('red_card', $this->away, $this->awayPlayer)],
            'result' => ['home_score' => 1, 'away_score' => 0],
        ]);

        $this->assertSame(['match_finished'], $this->pushTypes());
    }

    public function test_older_apps_without_the_clock_do_not_announce_goals(): void
    {
        $this->sync(['events' => [$this->event('goal', $this->home, $this->homePlayer)]]);

        $this->assertSame([], $this->pushes());
        $this->feed("/api/feed/matches/{$this->match->id}")->assertJsonPath('live', null);
    }

    public function test_the_clock_is_validated(): void
    {
        $this->postJson(
            "/api/referee/matches/{$this->match->id}/sync",
            ['live' => ['started_at' => 'ayer no', 'period' => 'tercer_tiempo']],
            $this->authHeader($this->referee->createToken('t')->plainTextToken)
        )->assertStatus(422);
    }
}
