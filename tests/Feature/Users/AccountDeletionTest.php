<?php

namespace Tests\Feature\Users;

use App\Contracts\Services\PhotoProcessorInterface;
use App\Core\Enum\LeagueRefereeStatus;
use App\Core\Enum\Message;
use App\Core\Enum\Role as RoleEnum;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\BillingPeriod;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\LeagueReferee;
use App\Models\Player;
use App\Models\Registration;
use App\Models\Roster;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\AccountDeletedNotification;
use App\Notifications\MatchesLeftWithoutRefereeNotification;
use App\Notifications\TeamsLeftWithoutManagerNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Rosters\InteractsWithRosters;
use Tests\TestCase;

/**
 * Eliminación definitiva de una cuenta: desde el panel (superadmin) y desde la app (el propio usuario).
 */
class AccountDeletionTest extends TestCase
{
    use InteractsWithRosters, RefreshDatabase;

    private const EMAIL = 'persona@mail.test';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Notification::fake();
        $this->createRole(RoleEnum::MANAGER);
    }

    /**
     * @return array<string, string>
     */
    private function headerFor(User $user): array
    {
        $this->app['auth']->forgetGuards();

        return $this->authHeader($user->createToken('t')->plainTextToken) + ['Accept' => 'application/json'];
    }

    /**
     * @return array<string, string>
     */
    private function superadminHeader(): array
    {
        $user = User::factory()->create();
        $user->roles()->attach($this->createRole(RoleEnum::SUPERADMIN));

        return $this->headerFor($user);
    }

    private function person(RoleEnum ...$roles): User
    {
        $user = User::factory()->create([
            'first_name' => 'Mariana',
            'last_name' => 'Quintero',
            'email' => self::EMAIL,
            'phone' => '5511112222',
            'user_code' => 'ABCD2345',
            'photo_url' => 'users/photos/mariana.webp',
        ]);
        Storage::disk('public')->put('users/photos/mariana.webp', 'foto');

        foreach ($roles as $role) {
            $user->roles()->attach($this->createRole($role));
        }

        if (in_array(RoleEnum::PLAYER, $roles, true)) {
            Player::factory()->create(['user_id' => $user->id, 'birth_date' => '1995-05-05', 'gender' => 'female', 'qr_code' => 'qr-de-mariana']);
        }

        return $user;
    }

    private function playerOf(User $user): Player
    {
        return Player::query()->where('user_id', $user->id)->firstOrFail();
    }

    private function match(Registration $home, Registration $away, User $referee, ?\DateTimeInterface $at, string $status = 'scheduled'): GameMatch
    {
        $match = new GameMatch;
        $match->forceFill([
            'tournament_id' => $home->tournament_id,
            'home_registration_id' => $home->id,
            'away_registration_id' => $away->id,
            'referee_user_id' => $referee->id,
            'phase' => 'regular_stage',
            'matchday' => 1,
            'match_datetime' => $at,
            'status' => $status,
        ])->save();

        return $match;
    }

    private function ban(Player $player, int $leagueId, ?\DateTimeInterface $liftedAt = null): void
    {
        DB::table('player_league_bans')->insert([
            'player_id' => $player->id, 'league_id' => $leagueId, 'reason' => 'Agresión',
            'banned_by_user_id' => User::factory()->create()->id, 'lifted_at' => $liftedAt,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sanction(Player $player, Tournament $tournament, bool $completed): void
    {
        DB::table('sanctions')->insert([
            'player_id' => $player->id, 'tournament_id' => $tournament->id, 'suspension_matches' => 2,
            'status' => $completed ? 'completed' : 'active', 'reason' => 'Roja directa', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function deleteFromPanel(User $user): TestResponse
    {
        return $this->deleteJson("/api/users/{$user->id}/account", [], $this->superadminHeader());
    }

    private function preview(User $user): TestResponse
    {
        return $this->getJson("/api/users/{$user->id}/account-deletion-preview", $this->superadminHeader());
    }

    public function test_empties_the_personal_data_and_revokes_every_access(): void
    {
        $user = $this->person(RoleEnum::PLAYER, RoleEnum::MANAGER, RoleEnum::REFEREE);
        $password = $user->password;
        $user->createToken('celular');
        $user->pushTokens()->create(['token' => 'ExponentPushToken[x]', 'platform' => 'ios']);
        DB::table('password_reset_tokens')->insert(['email' => self::EMAIL, 'code' => 'x', 'expires_at' => now()->addHour(), 'created_at' => now()]);

        $this->deleteFromPanel($user)->assertNoContent();

        $this->assertSoftDeleted($user);
        $row = User::query()->withTrashed()->findOrFail($user->id);
        $this->assertSame('Usuario eliminado', $row->first_name.' '.$row->last_name);
        $this->assertSame("deleted-{$user->id}@deleted.invalid", $row->email);
        $this->assertNull($row->phone);
        $this->assertNull($row->user_code);
        $this->assertNull($row->photo_url);
        $this->assertFalse($row->is_active);
        $this->assertNotSame($password, $row->password);
        Storage::disk('public')->assertMissing('users/photos/mariana.webp');

        $player = $this->playerOf($user);
        $this->assertNull($player->birth_date);
        $this->assertNotSame('qr-de-mariana', $player->qr_code);
        $this->assertSame('female', $player->gender->value);

        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);
        $this->assertDatabaseEmpty('push_tokens');
        $this->assertDatabaseEmpty('password_reset_tokens');
        $this->assertDatabaseEmpty('blocked_identities');

        Notification::assertSentOnDemand(
            AccountDeletedNotification::class,
            fn (AccountDeletedNotification $mail, array $channels, AnonymousNotifiable $to) => $to->routes['mail'] === self::EMAIL
        );
    }

    public function test_a_player_keeps_the_spot_only_in_tournaments_already_started(): void
    {
        $user = $this->person(RoleEnum::PLAYER);
        $player = $this->playerOf($user);
        $rows = [];

        foreach (TournamentStatus::cases() as $status) {
            [$registration] = $this->registrationWithManager($this->mixedTournament(['status' => $status, 'name' => $status->value]));
            $rows[$status->value] = $this->rosterRow($registration, $player, RosterStatus::ACTIVE);
        }

        [$other] = $this->registrationWithManager($this->mixedTournament());
        $pending = $this->rosterRow($other, $player, RosterStatus::PENDING);

        $this->preview($user)
            ->assertOk()
            ->assertJsonPath('can_delete', true)
            ->assertJsonPath('retained_rosters.*.tournament', ['in_progress', 'playoffs'])
            ->assertJsonPath('retained_rosters.0.jersey_number', 10)
            ->assertJsonPath('released_rosters.*.tournament', ['planning'])
            ->assertJsonPath('cancelled_requests', 1)
            ->assertJsonPath('stores_blocked_identity', false);

        // La vista previa no cambia nada.
        $this->assertSame(RosterStatus::PENDING, $pending->refresh()->status);
        $this->assertNotSoftDeleted($user);

        $this->deleteFromPanel($user)->assertNoContent();

        $this->assertSame(RosterStatus::RELEASED, $rows['planning']->refresh()->status);
        $this->assertSame(RosterStatus::ACTIVE, $rows['in_progress']->refresh()->status);
        $this->assertSame(RosterStatus::ACTIVE, $rows['playoffs']->refresh()->status);
        $this->assertSame(RosterStatus::ACTIVE, $rows['finished']->refresh()->status);
        $this->assertSame(RosterStatus::CANCELLED, $pending->refresh()->status);
    }

    public function test_the_league_admin_still_sees_the_deleted_player_in_the_roster_and_can_remove_it(): void
    {
        $user = $this->person(RoleEnum::PLAYER);
        $tournament = $this->mixedTournament(['status' => TournamentStatus::IN_PROGRESS]);
        [$registration, $manager] = $this->registrationWithManager($tournament);
        $roster = $this->rosterRow($registration, $this->playerOf($user), RosterStatus::ACTIVE);
        $this->deleteFromPanel($user)->assertNoContent();

        $admin = League::query()->findOrFail($tournament->league_id)->admin;
        $url = "/api/leagues/{$tournament->league_id}/tournaments/{$tournament->id}/registrations/{$registration->id}/roster";

        $this->getJson($url, $this->headerFor($admin))
            ->assertOk()
            ->assertJsonPath('data.0.player.first_name', 'Usuario')
            ->assertJsonPath('data.0.player.last_name', 'eliminado')
            ->assertJsonPath('data.0.player.photo_url', null);

        $this->getJson("/api/manager/registrations/{$registration->id}/roster", $this->headerFor($manager))
            ->assertOk()
            ->assertSee('eliminado');

        // En la lista de jugadores ya no aparece; su ficha sigue abriendo.
        $this->getJson("/api/leagues/{$tournament->league_id}/players", $this->headerFor($admin))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/leagues/{$tournament->league_id}/players/{$roster->player_id}", $this->headerFor($admin))
            ->assertOk()
            ->assertJsonPath('birth_date', null)
            ->assertJsonPath('age', null);

        $this->patchJson("{$url}/{$roster->id}/remove", ['removal_reason' => 'Eliminó su cuenta'], $this->headerFor($admin))->assertOk();
        $this->assertSame(RosterStatus::REMOVED, $roster->refresh()->status);
    }

    public function test_a_deleted_player_can_no_longer_be_validated_by_the_referee(): void
    {
        $user = $this->person(RoleEnum::PLAYER);
        $player = $this->playerOf($user);
        $tournament = $this->mixedTournament(['status' => TournamentStatus::IN_PROGRESS]);
        [$home] = $this->registrationWithManager($tournament);
        [$away] = $this->registrationWithManager($tournament);
        $this->rosterRow($home, $player, RosterStatus::ACTIVE);
        $referee = User::factory()->create();
        $referee->roles()->attach($this->createRole(RoleEnum::REFEREE));
        LeagueReferee::factory()->create(['league_id' => $tournament->league_id, 'user_id' => $referee->id]);
        $match = $this->match($home, $away, $referee, now());

        $this->deleteFromPanel($user)->assertNoContent();

        $this->getJson("/api/referee/matches/{$match->id}/rosters", $this->headerFor($referee))
            ->assertOk()
            ->assertJsonCount(0, 'teams.0.players');

        $this->postJson("/api/referee/matches/{$match->id}/sync", [
            'scans' => [
                ['client_uuid' => (string) Str::uuid(), 'scanned_code' => 'qr-de-mariana', 'scanned_at' => now()->toIso8601String()],
                ['client_uuid' => (string) Str::uuid(), 'method' => 'manual', 'player_id' => $player->id, 'scanned_at' => now()->toIso8601String()],
            ],
            'events' => [],
        ], $this->headerFor($referee))
            ->assertOk()
            ->assertJsonPath('scans.0.result', 'unknown_qr')
            ->assertJsonPath('scans.1.result', 'not_registered');
    }

    public function test_the_teams_of_a_manager_are_left_without_one_and_the_league_admin_is_told(): void
    {
        $user = $this->person(RoleEnum::MANAGER);
        [$league] = $this->leagueWithAdminHeader();
        $teams = Team::factory()->count(2)->create(['league_id' => $league->id, 'manager_user_id' => $user->id]);
        $tournament = Tournament::factory()->create(['league_id' => $league->id]);
        $registration = Registration::factory()->create(['team_id' => $teams[0]->id, 'tournament_id' => $tournament->id]);
        $request = Roster::factory()->forRegistration($registration)->status(RosterStatus::PENDING)->create(['requested_by_user_id' => $user->id]);

        $this->preview($user)->assertOk()
            ->assertJsonCount(2, 'teams_without_manager')
            ->assertJsonPath('teams_without_manager.0.league', $league->name)
            ->assertJsonPath('cancelled_requests', 1);

        $this->deleteFromPanel($user)->assertNoContent();

        $this->assertNull($teams[0]->refresh()->manager_user_id);
        $this->assertNull($teams[1]->refresh()->manager_user_id);
        $this->assertSame(RosterStatus::CANCELLED, $request->refresh()->status);
        // Un solo correo por liga, con todos sus equipos.
        Notification::assertSentToTimes($league->admin, TeamsLeftWithoutManagerNotification::class, 1);
        Notification::assertSentTo($league->admin, function (TeamsLeftWithoutManagerNotification $mail) use ($league, $teams): bool {
            $text = implode(' ', $mail->toMail($league->admin)->introLines);

            return str_contains($text, $teams[0]->name) && str_contains($text, $teams[1]->name);
        });
    }

    public function test_a_referee_is_deactivated_and_only_the_upcoming_matches_lose_it(): void
    {
        $user = $this->person(RoleEnum::REFEREE);
        $tournament = $this->mixedTournament(['status' => TournamentStatus::IN_PROGRESS]);
        [$home] = $this->registrationWithManager($tournament);
        [$away] = $this->registrationWithManager($tournament);
        $link = LeagueReferee::factory()->create(['league_id' => $tournament->league_id, 'user_id' => $user->id]);
        $upcoming = $this->match($home, $away, $user, now()->addDays(3)->setTime(20, 0));
        $undated = $this->match($home, $away, $user, null);
        $past = $this->match($home, $away, $user, now()->subDay());
        $played = $this->match($home, $away, $user, now()->addHour(), 'played');

        $this->preview($user)->assertOk()->assertJsonPath('matches_without_referee.*.id', [$upcoming->id, $undated->id]);

        $this->deleteFromPanel($user)->assertNoContent();

        $this->assertSame(LeagueRefereeStatus::INACTIVE, $link->refresh()->status);
        $this->assertNull($upcoming->refresh()->referee_user_id);
        $this->assertNull($undated->refresh()->referee_user_id);
        $this->assertSame($user->id, $past->refresh()->referee_user_id);
        $this->assertSame($user->id, $played->refresh()->referee_user_id);

        $admin = League::query()->findOrFail($tournament->league_id)->admin;
        Notification::assertSentTo($admin, function (MatchesLeftWithoutRefereeNotification $mail) use ($admin): bool {
            $text = implode(' ', $mail->toMail($admin)->introLines);

            return str_contains($text, '29 de octubre, 8:00 pm') && str_contains($text, 'sin fecha');
        });
    }

    /**
     * @return array<string, array{string}>
     */
    public static function penalties(): array
    {
        return ['veto de liga' => ['ban'], 'sanción sin cumplir' => ['sanction']];
    }

    #[DataProvider('penalties')]
    public function test_an_active_penalty_blocks_the_same_email_without_storing_it(string $reason): void
    {
        $user = $this->person(RoleEnum::PLAYER);
        $tournament = $this->mixedTournament();
        $reason === 'ban' ? $this->ban($this->playerOf($user), $tournament->league_id) : $this->sanction($this->playerOf($user), $tournament, false);

        $this->preview($user)->assertOk()->assertJsonPath('stores_blocked_identity', true);
        $this->deleteFromPanel($user)->assertNoContent();

        $this->assertDatabaseCount('blocked_identities', 1);
        $this->assertDatabaseHas('blocked_identities', [
            'email_hash' => hash_hmac('sha256', self::EMAIL, config('app.identity_hash_key')),
            'league_id' => $tournament->league_id,
            'reason' => $reason,
        ]);

        $error = ['code' => 422, 'error' => Message::IDENTITY_BLOCKED];
        $signup = [
            'first_name' => 'Mariana', 'last_name' => 'Quintero', 'email' => ' Persona@Mail.test ', 'phone' => '5511112222',
            'password' => 'secreta123', 'password_confirmation' => 'secreta123', 'birth_date' => '1995-05-05', 'gender' => 'female',
        ];
        $this->mock(PhotoProcessorInterface::class, fn (MockInterface $mock) => $mock->shouldReceive('process')->andReturn('webp'));

        $this->postJson('/api/register/check', $signup)->assertUnprocessable()->assertExactJson($error);
        $this->post('/api/register', $signup + ['client' => 'mobile', 'photo' => UploadedFile::fake()->image('s.jpg', 600, 800)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertExactJson($error);
        $this->assertSame([], Storage::disk('public')->files('users/photos'));

        // Altas y cambio de correo desde el panel.
        $data = ['first_name' => 'Mariana', 'last_name' => 'Quintero', 'email' => 'PERSONA@mail.test', 'phone' => null];
        $this->postJson('/api/users', $data + ['roles' => [RoleEnum::MANAGER->value]], $this->superadminHeader())
            ->assertUnprocessable()->assertExactJson($error);
        $this->postJson("/api/leagues/{$tournament->league_id}/referees", $data, $this->superadminHeader())
            ->assertUnprocessable()->assertExactJson($error);

        $other = $this->createManagerUser();
        $this->putJson("/api/users/{$other->id}", $data + ['roles' => [RoleEnum::MANAGER->value], 'is_active' => true], $this->superadminHeader())
            ->assertUnprocessable()->assertExactJson($error);
    }

    public function test_without_an_active_penalty_nothing_is_stored_and_the_email_is_free(): void
    {
        $user = $this->person(RoleEnum::PLAYER);
        $tournament = $this->mixedTournament();
        $this->ban($this->playerOf($user), $tournament->league_id, now());
        $this->sanction($this->playerOf($user), $tournament, true);

        $this->deleteFromPanel($user)->assertNoContent();

        $this->assertDatabaseEmpty('blocked_identities');
        $this->postJson('/api/users', [
            'first_name' => 'Mariana', 'last_name' => 'Quintero', 'email' => self::EMAIL, 'phone' => '5511112222', 'roles' => [RoleEnum::MANAGER->value],
        ], $this->superadminHeader())->assertCreated();
    }

    public function test_a_league_admin_with_leagues_is_rejected_with_the_list(): void
    {
        $user = $this->person(RoleEnum::LEAGUE_ADMIN);
        $league = League::factory()->create(['admin_user_id' => $user->id, 'name' => 'Liga Norte']);
        $tournament = Tournament::factory()->create(['league_id' => $league->id]);
        $this->billingPeriod($tournament);

        $this->preview($user)->assertOk()
            ->assertJsonPath('can_delete', false)
            ->assertJsonPath('administered_leagues', [['id' => $league->id, 'name' => 'Liga Norte']])
            ->assertJsonPath('open_billing.0.tournament.id', $tournament->id)
            ->assertJsonPath('open_billing.0.pending_periods', 1)
            ->assertJsonPath('open_billing.0.open_periods', 1)
            ->assertJsonPath('keeps_billing_records', true);

        $this->deleteFromPanel($user)
            ->assertUnprocessable()
            ->assertJsonPath('error.leagues', [['id' => $league->id, 'name' => 'Liga Norte']])
            ->assertJsonPath('error.message', Message::getMessageUserAdministersLeagues(1, 'eliminar la cuenta'));

        $this->assertNotSoftDeleted($user);
        $this->assertSame(self::EMAIL, $user->refresh()->email);
        Notification::assertNothingSent();
    }

    public function test_a_league_admin_without_leagues_is_anonymized_and_the_billing_is_kept(): void
    {
        $user = $this->person(RoleEnum::LEAGUE_ADMIN);
        $league = League::factory()->create(['admin_user_id' => $user->id]);
        $period = $this->billingPeriod(Tournament::factory()->create(['league_id' => $league->id]));
        $before = DB::table('billing_periods')->get()->all();
        $league->update(['admin_user_id' => $this->createLeagueAdmin()->id]);

        $this->preview($user)->assertOk()->assertJsonPath('can_delete', true)->assertJsonPath('open_billing', []);
        $this->deleteFromPanel($user)->assertNoContent();

        $this->assertSoftDeleted($user);
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
        $this->assertDatabaseEmpty('blocked_identities');
        $this->assertDatabaseHas('billing_periods', ['id' => $period->id]);
        $this->assertEquals($before, DB::table('billing_periods')->get()->all());
    }

    public function test_the_email_mentions_only_what_each_role_had(): void
    {
        foreach ([RoleEnum::PLAYER, RoleEnum::MANAGER, RoleEnum::REFEREE, RoleEnum::LEAGUE_ADMIN] as $role) {
            Notification::fake();
            $this->deleteFromPanel($this->person($role))->assertNoContent();

            Notification::assertSentOnDemand(
                AccountDeletedNotification::class,
                function (AccountDeletedNotification $mail) use ($role): bool {
                    $text = implode(' ', $mail->toMail(new AnonymousNotifiable)->introLines);

                    return str_contains($text, 'pagos') === ($role === RoleEnum::LEAGUE_ADMIN)
                        && str_contains($text, 'fecha de nacimiento') === ($role === RoleEnum::PLAYER)
                        && str_contains($text, 'código QR') === ($role === RoleEnum::PLAYER);
                }
            );
        }
    }

    /**
     * @return array<string, array{RoleEnum, array<string, null>, string}>
     */
    public static function storedData(): array
    {
        return [
            'administrador sin teléfono ni foto' => [RoleEnum::LEAGUE_ADMIN, ['phone' => null, 'photo_url' => null], 'nombre, correo, clave y datos de acceso'],
            'árbitro sin foto' => [RoleEnum::REFEREE, ['photo_url' => null], 'nombre, correo, teléfono, clave y datos de acceso'],
            'delegado sin teléfono' => [RoleEnum::MANAGER, ['phone' => null], 'nombre, correo, foto, clave y datos de acceso'],
            'jugador' => [RoleEnum::PLAYER, [], 'nombre, correo, teléfono, foto, fecha de nacimiento, clave, código QR y datos de acceso'],
        ];
    }

    /**
     * @param  array<string, null>  $missing
     */
    #[DataProvider('storedData')]
    public function test_the_email_only_mentions_the_data_the_person_had(RoleEnum $role, array $missing, string $expected): void
    {
        $user = $this->person($role);
        $user->forceFill($missing)->save();

        $this->deleteFromPanel($user)->assertNoContent();

        Notification::assertSentOnDemand(
            AccountDeletedNotification::class,
            fn (AccountDeletedNotification $mail): bool => in_array("Borramos tu {$expected}.", $mail->toMail(new AnonymousNotifiable)->introLines, true)
        );
    }

    private function billingPeriod(Tournament $tournament): BillingPeriod
    {
        $period = new BillingPeriod;
        $period->forceFill([
            'tournament_id' => $tournament->id, 'league_id' => $tournament->league_id, 'number' => 1,
            'starts_on' => now()->subDays(5), 'ends_on' => now()->addDays(25),
            'list_price' => 500, 'discount_amount' => 0, 'amount' => 500, 'payment_status' => 'pending',
        ])->save();

        return $period;
    }

    public function test_only_the_superadmin_uses_the_panel_action_and_never_on_a_superadmin(): void
    {
        $user = $this->person(RoleEnum::PLAYER);

        foreach ([RoleEnum::LEAGUE_ADMIN, RoleEnum::PLAYER] as $role) {
            $header = $this->headerForRole($role);
            $this->app['auth']->forgetGuards();
            $this->getJson("/api/users/{$user->id}/account-deletion-preview", $header)->assertForbidden();
            $this->deleteJson("/api/users/{$user->id}/account", [], $header)->assertForbidden();
        }

        $superadmin = User::factory()->create();
        $superadmin->roles()->attach($this->createRole(RoleEnum::SUPERADMIN));
        $this->preview($superadmin)->assertForbidden();
        $this->deleteFromPanel($superadmin)->assertForbidden()->assertJsonPath('error', Message::SUPERADMIN_PROTECTED);
        $this->assertNotSoftDeleted($superadmin);
        $this->assertNotSoftDeleted($user);
    }

    public function test_the_former_soft_delete_no_longer_exists(): void
    {
        $user = $this->person(RoleEnum::PLAYER);

        $this->deleteJson("/api/users/{$user->id}", [], $this->superadminHeader())->assertStatus(405);

        $this->assertNotSoftDeleted($user);
    }

    public function test_a_user_without_roles_or_with_a_pending_invitation_can_be_deleted(): void
    {
        $withoutRoles = User::factory()->create();
        $pending = User::factory()->create(['email_verified_at' => null]);
        $pending->roles()->attach($this->createRole(RoleEnum::REFEREE));

        foreach ([$withoutRoles, $pending] as $user) {
            $this->preview($user)->assertOk()->assertJsonPath('can_delete', true);
            $this->deleteFromPanel($user)->assertNoContent();
            $this->assertSoftDeleted($user);
            $this->assertDatabaseMissing('users', ['email' => $user->email]);
        }
    }

    public function test_a_pending_account_gets_no_email_but_its_league_is_told(): void
    {
        foreach ([RoleEnum::PLAYER, RoleEnum::REFEREE, RoleEnum::LEAGUE_ADMIN, RoleEnum::MANAGER] as $role) {
            Notification::fake();
            $user = $this->person($role);
            $user->forceFill(['email_verified_at' => null])->save();
            $team = $role === RoleEnum::MANAGER ? Team::factory()->create(['manager_user_id' => $user->id]) : null;

            $this->deleteFromPanel($user)->assertNoContent();

            $this->assertSoftDeleted($user);
            Notification::assertSentOnDemandTimes(AccountDeletedNotification::class, 0);
            $this->assertSame($team === null ? 0 : 1, Notification::sent($team?->league?->admin ?? $user, TeamsLeftWithoutManagerNotification::class)->count());
        }
    }

    public function test_a_failed_email_does_not_undo_the_deletion(): void
    {
        $user = $this->person(RoleEnum::MANAGER);
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP caído'));

        $this->deleteFromPanel($user)->assertNoContent();

        $this->assertSoftDeleted($user);
    }

    public function test_the_user_deletes_its_own_account_from_the_app(): void
    {
        $user = $this->person(RoleEnum::PLAYER);
        $header = $this->headerFor($user);

        $this->deleteJson('/api/user', [], $header)->assertUnprocessable()->assertJsonStructure(['error' => ['password']]);
        $this->deleteJson('/api/user', ['password' => 'otra'], $header)
            ->assertUnprocessable()
            ->assertExactJson(['code' => 422, 'error' => Message::ACCOUNT_DELETION_PASSWORD_INVALID]);
        $this->assertNotSoftDeleted($user);

        $this->deleteJson('/api/user', ['password' => 'password'], $header)->assertNoContent();

        $this->assertSoftDeleted($user);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/user', $header)->assertUnauthorized();
        $this->postJson('/api/login', ['email' => self::EMAIL, 'password' => 'password', 'client' => 'mobile'])->assertUnauthorized();
    }

    public function test_the_app_never_deletes_administrators(): void
    {
        foreach ([[RoleEnum::SUPERADMIN], [RoleEnum::LEAGUE_ADMIN], [RoleEnum::LEAGUE_ADMIN, RoleEnum::PLAYER]] as $roles) {
            $user = User::factory()->create();
            foreach ($roles as $role) {
                $user->roles()->attach($this->createRole($role));
            }

            $this->deleteJson('/api/user', ['password' => 'password'], $this->headerFor($user))->assertForbidden();
            $this->assertNotSoftDeleted($user);
        }
    }
}
