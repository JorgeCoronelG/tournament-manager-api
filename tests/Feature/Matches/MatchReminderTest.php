<?php

namespace Tests\Feature\Matches;

use App\Core\Enum\LeagueRefereeStatus;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\Field;
use App\Models\GameMatch;
use App\Models\LeagueReferee;
use App\Models\Player;
use App\Models\PushToken;
use App\Models\Registration;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Rosters\InteractsWithRosters;
use Tests\TestCase;

/**
 * Recordatorios push 3 días y 1 día antes del partido.
 */
class MatchReminderTest extends TestCase
{
    use InteractsWithRosters, RefreshDatabase;

    private Tournament $tournament;

    private Registration $home;

    private Registration $away;

    private User $homeManager;

    private User $awayManager;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([ExpoPushChannel::ENDPOINT => Http::response(['data' => []])]);
        // Jueves; en 3 días es domingo.
        $this->travelTo(now()->setDate(2026, 12, 31)->setTime(10, 0));

        $this->tournament = $this->mixedTournament(['status' => TournamentStatus::IN_PROGRESS]);
        [$this->home, $this->homeManager] = $this->registrationWithManager($this->tournament);
        [$this->away, $this->awayManager] = $this->registrationWithManager($this->tournament);
        Team::query()->whereKey($this->home->team_id)->update(['name' => 'Halcones']);
        Team::query()->whereKey($this->away->team_id)->update(['name' => 'UDG']);
    }

    private function match(int $days, int $hour = 20, ?User $referee = null, bool $withField = true): GameMatch
    {
        $match = new GameMatch;
        $match->forceFill([
            'tournament_id' => $this->tournament->id,
            'home_registration_id' => $this->home->id,
            'away_registration_id' => $this->away->id,
            'referee_user_id' => $referee?->id,
            'field_id' => $withField ? Field::factory()->create(['league_id' => $this->tournament->league_id, 'name' => 'Cancha Demo'])->id : null,
            'phase' => 'regular_stage',
            'matchday' => 1,
            'match_datetime' => now()->addDays($days)->setTime($hour, 0),
            'status' => 'scheduled',
        ])->save();

        return $match;
    }

    private function phone(?User $user, string $name): void
    {
        PushToken::query()->create(['user_id' => $user?->id, 'token' => $name]);
    }

    private function playerWithPhone(Registration $registration, string $phone, RosterStatus $status = RosterStatus::ACTIVE): Player
    {
        $player = $this->player();
        $this->rosterRow($registration, $player, $status, random_int(1, 90));
        $this->phone($player->user, $phone);

        return $player;
    }

    private function referee(): User
    {
        $referee = User::factory()->create(['email_verified_at' => now()]);
        LeagueReferee::factory()->create(['league_id' => $this->tournament->league_id, 'user_id' => $referee->id, 'status' => LeagueRefereeStatus::ACTIVE]);

        return $referee;
    }

    /**
     * @return array<string, array<string, mixed>> Mensajes por celular
     */
    private function remind(): array
    {
        $before = count(Http::recorded());
        $this->artisan('matches:remind')->assertSuccessful();
        $messages = [];

        foreach (Http::recorded()->slice($before) as [$request]) {
            assert($request instanceof Request);
            foreach ($request->data() as $message) {
                $this->assertArrayNotHasKey($message['to'], $messages);
                $messages[$message['to']] = $message;
            }
        }

        return $messages;
    }

    public function test_each_role_gets_its_text_once(): void
    {
        $referee = $this->referee();
        $this->playerWithPhone($this->home, 'jugador');
        $this->phone($this->awayManager, 'delegado');
        $this->phone($referee, 'arbitro');
        $match = $this->match(3, referee: $referee);

        $messages = $this->remind();
        $this->assertCount(3, $messages);
        $this->assertSame(['Juegas el domingo', "Halcones vs UDG\n8:00 p.m. · Cancha Demo"], [$messages['jugador']['title'], $messages['jugador']['body']]);
        $this->assertSame(['UDG juega el domingo', "vs Halcones\n8:00 p.m. · Cancha Demo"], [$messages['delegado']['title'], $messages['delegado']['body']]);
        $this->assertSame(['Arbitras el domingo', "Halcones vs UDG\n8:00 p.m. · Cancha Demo"], [$messages['arbitro']['title'], $messages['arbitro']['body']]);
        $this->assertSame(['type' => 'match_reminder', 'role' => 'player', 'match_id' => $match->id], $messages['jugador']['data']);
        $this->assertSame('reminder-player-2027-01-03', $messages['jugador']['tag']);

        $this->assertSame([], $this->remind());

        // Dos días después sale el de "mañana", con el mismo identificador para ocupar el lugar del anterior.
        $this->travel(1)->days();
        $this->assertSame([], $this->remind());
        $this->travel(1)->days();
        $messages = $this->remind();
        $this->assertSame('Mañana juegas', $messages['jugador']['title']);
        $this->assertSame('Mañana juega UDG', $messages['delegado']['title']);
        $this->assertSame('Mañana arbitras', $messages['arbitro']['title']);
        $this->assertSame("Halcones vs UDG\n8:00 p.m. · Cancha Demo\nAbre Velto y descarga las plantillas", $messages['arbitro']['body']);
        $this->assertSame('reminder-player-2027-01-03', $messages['jugador']['collapseId']);
    }

    public function test_several_matches_the_same_day_are_one_notice_without_details(): void
    {
        $referee = $this->referee();
        $this->playerWithPhone($this->home, 'jugador');
        $this->phone($this->homeManager, 'delegado');
        $this->phone($referee, 'arbitro');
        $this->match(1, 9, $referee);
        $this->match(1, 20, $referee);

        $messages = $this->remind();
        $this->assertSame('Mañana juegas 2 partidos', $messages['jugador']['title']);
        $this->assertSame('Mañana Halcones juega 2 partidos', $messages['delegado']['title']);
        $this->assertSame('Mañana arbitras 2 partidos', $messages['arbitro']['title']);
        $this->assertSame('Abre Velto para ver los horarios', $messages['jugador']['body']);
        $this->assertSame(['type' => 'match_reminder', 'role' => 'referee'], $messages['arbitro']['data']);
    }

    public function test_a_manager_of_two_teams_and_a_match_without_field(): void
    {
        Team::query()->whereKey($this->away->team_id)->update(['manager_user_id' => $this->homeManager->id]);
        $this->playerWithPhone($this->home, 'jugador');
        $this->phone($this->homeManager, 'delegado');
        $this->match(3, 9, withField: false);

        $messages = $this->remind();
        $this->assertSame('El domingo juegan tus 2 equipos', $messages['delegado']['title']);
        $this->assertSame("Halcones vs UDG\n9:00 a.m.", $messages['jugador']['body']);
    }

    public function test_who_cannot_play_is_left_out_and_a_playing_manager_gets_only_one(): void
    {
        $this->playerWithPhone($this->home, 'baja', RosterStatus::REMOVED);
        $suspended = $this->playerWithPhone($this->home, 'suspendido');
        $banned = $this->playerWithPhone($this->home, 'vetado');
        $both = $this->playerWithPhone($this->away, 'ambos');
        Team::query()->whereKey($this->away->team_id)->update(['manager_user_id' => $both->user_id]);
        $match = $this->match(1);
        DB::table('sanctions')->insert([
            'player_id' => $suspended->id, 'tournament_id' => $this->tournament->id, 'match_id' => $match->id,
            'suspension_matches' => 1, 'is_completed' => false, 'is_permanent' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('player_league_bans')->insert([
            'player_id' => $banned->id, 'league_id' => $this->tournament->league_id, 'reason' => 'Agresión',
            'banned_by_user_id' => $this->homeManager->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $messages = $this->remind();
        $this->assertSame(['ambos'], array_keys($messages));
        $this->assertSame('Mañana juegas', $messages['ambos']['title']);
    }

    public function test_only_scheduled_matches_of_running_tournaments(): void
    {
        $this->playerWithPhone($this->home, 'jugador');
        $match = $this->match(1);
        $match->forceFill(['status' => 'cancelled'])->save();
        $this->match(2);
        $this->assertSame([], $this->remind());

        $match->forceFill(['status' => 'scheduled'])->save();
        $this->tournament->forceFill(['status' => TournamentStatus::PLANNING])->save();
        $this->assertSame([], $this->remind());
    }
}
