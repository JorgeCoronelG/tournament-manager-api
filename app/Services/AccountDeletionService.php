<?php

namespace App\Services;

use App\Contracts\Repositories\AccountDeletionRepositoryInterface;
use App\Contracts\Repositories\AuthRepositoryInterface;
use App\Contracts\Repositories\PasswordResetRepositoryInterface;
use App\Contracts\Services\AccountDeletionServiceInterface;
use App\Contracts\Services\BlockedIdentityServiceInterface;
use App\Core\Enum\Message;
use App\Core\Enum\Role as RoleEnum;
use App\Core\Enum\UserAccountStatus;
use App\Exceptions\CustomErrorException;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\Roster;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\AccountDeletedNotification;
use App\Notifications\MatchesLeftWithoutRefereeNotification;
use App\Notifications\TeamsLeftWithoutManagerNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Eliminación de cuenta: inmediata y sin vuelta atrás. No borra filas, las anonimiza, porque estadísticas, partidos,
 * plantillas y pagos dependen de ellas.
 */
class AccountDeletionService implements AccountDeletionServiceInterface
{
    public function __construct(
        protected AccountDeletionRepositoryInterface $accountRepository,
        protected AuthRepositoryInterface $authRepository,
        protected PasswordResetRepositoryInterface $passwordResetRepository,
        protected BlockedIdentityServiceInterface $blockedIdentityService,
    ) {}

    public function preview(int $userId): array
    {
        $user = User::query()->findOrFail($userId);
        $this->guardNotSuperadmin($user);

        $leagues = $this->accountRepository->administeredLeagues($user);

        return [
            'can_delete' => $leagues->isEmpty(),
            'administered_leagues' => $this->leagueRows($leagues),
            'open_billing' => $this->accountRepository->tournamentsWithOpenBilling($leagues)
                ->map(fn (Tournament $tournament): array => [
                    'tournament' => ['id' => $tournament->id, 'name' => $tournament->name],
                    'league' => $tournament->league?->name,
                    'pending_periods' => $tournament->getAttribute('pending_periods'),
                    'open_periods' => $tournament->getAttribute('open_periods'),
                ])->values()->all(),
            'keeps_billing_records' => $this->hasRole($user, RoleEnum::LEAGUE_ADMIN),
            'retained_rosters' => $this->rosterRows($this->accountRepository->retainedRosters($user)),
            'released_rosters' => $this->rosterRows($this->accountRepository->releasableRosters($user)),
            'cancelled_requests' => $this->accountRepository->countPendingRequests($user),
            'teams_without_manager' => $this->accountRepository->managedTeams($user)
                ->map(fn (Team $team): array => ['id' => $team->id, 'name' => $team->name, 'league' => $team->league?->name])
                ->values()->all(),
            'matches_without_referee' => $this->accountRepository->upcomingMatches($user)
                ->map(fn (GameMatch $match): array => [
                    'id' => $match->id,
                    'match_datetime' => $match->match_datetime,
                    'home' => $match->home?->team?->name,
                    'away' => $match->away?->team?->name,
                    'tournament' => $match->tournament?->name,
                    'league' => $match->tournament?->league?->name,
                ])->values()->all(),
            'stores_blocked_identity' => $this->accountRepository->activePenalties($user) !== [],
        ];
    }

    public function deleteByAdmin(int $userId): void
    {
        $this->delete($userId);
    }

    public function deleteOwn(User $user, string $password): void
    {
        $this->guardNotSuperadmin($user);

        if ($this->hasRole($user, RoleEnum::LEAGUE_ADMIN)) {
            throw new CustomErrorException(Message::AUTHORIZATION_EXCEPTION, Response::HTTP_FORBIDDEN);
        }

        if (! Hash::check($password, $user->password)) {
            throw new CustomErrorException(Message::ACCOUNT_DELETION_PASSWORD_INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->delete($user->id);
    }

    private function delete(int $userId): void
    {
        [$email, $firstName, $wasPending, $wasLeagueAdmin, $erased, $photo, $teams, $matches] = DB::transaction(function () use ($userId): array {
            $user = $this->accountRepository->lockUser($userId);
            $this->guardNotSuperadmin($user);
            $this->guardNotLeagueAdministrator($user);

            $email = $user->email;
            $firstName = (string) $user->first_name;
            $wasPending = $user->accountStatus() === UserAccountStatus::PENDING;
            $wasLeagueAdmin = $this->hasRole($user, RoleEnum::LEAGUE_ADMIN);
            $erased = $this->optionalData($user);
            $photo = $user->getRawOriginal('photo_url');
            $teams = $this->accountRepository->managedTeams($user);
            $matches = $this->accountRepository->upcomingMatches($user);

            $this->blockedIdentityService->block($email, $this->accountRepository->activePenalties($user));

            $this->accountRepository->releaseRosters($this->accountRepository->releasableRosters($user));
            $this->accountRepository->cancelPendingRequests($user);
            $this->accountRepository->clearManager($teams);
            $this->accountRepository->clearReferee($matches);
            $this->accountRepository->deactivateReferee($user);

            $user->pushTokens()->delete();
            $this->passwordResetRepository->delete($email);
            $this->authRepository->revokeAllTokens($user);
            $this->accountRepository->anonymize($user);

            return [$email, $firstName, $wasPending, $wasLeagueAdmin, $erased, $photo, $teams, $matches];
        });

        // Lo que no se puede deshacer (archivo y correos) va después de confirmar la transacción. Los datos originales
        // solo viven en memoria. Un correo que falla se reporta, pero la cuenta ya quedó eliminada.
        if (is_string($photo) && str_starts_with($photo, SignupService::PHOTO_DIRECTORY.'/')) {
            rescue(fn () => Storage::disk('public')->delete($photo));
        }

        // Quien nunca activó su cuenta no recibe el correo: pudo escribirse mal y le llegaría a un desconocido.
        if (! $wasPending) {
            rescue(fn () => Notification::route('mail', $email)->notify(new AccountDeletedNotification($firstName, $erased, $wasLeagueAdmin)));
        }

        $this->notifyLeagueAdmins($teams, $matches);
    }

    /**
     * Los datos opcionales que la persona sí tiene: el correo no debe mencionar una foto o un teléfono que nunca dio.
     *
     * @return list<string>
     */
    private function optionalData(User $user): array
    {
        $player = $user->player;

        return array_keys(array_filter([
            'teléfono' => filled($user->phone),
            'foto' => filled($user->getRawOriginal('photo_url')),
            'fecha de nacimiento' => $player?->birth_date !== null,
            'clave' => filled($user->user_code),
            'código QR' => filled($player?->qr_code),
        ]));
    }

    /**
     * Un correo por liga con los equipos que quedaron sin delegado y otro con los partidos sin árbitro.
     *
     * @param  Collection<int, Team>  $teams
     * @param  Collection<int, GameMatch>  $matches
     */
    private function notifyLeagueAdmins(Collection $teams, Collection $matches): void
    {
        foreach ($teams->groupBy('league_id') as $leagueTeams) {
            $league = $leagueTeams->first()?->league;

            if ($league !== null) {
                rescue(fn () => $league->admin?->notify(new TeamsLeftWithoutManagerNotification($league, $leagueTeams)));
            }
        }

        foreach ($matches->groupBy(fn (GameMatch $match) => (int) $match->tournament?->league_id) as $leagueMatches) {
            $league = $leagueMatches->first()?->tournament?->league;

            if ($league !== null) {
                rescue(fn () => $league->admin?->notify(new MatchesLeftWithoutRefereeNotification($league, $leagueMatches)));
            }
        }
    }

    /**
     * @throws CustomErrorException
     */
    private function guardNotSuperadmin(User $user): void
    {
        if ($this->hasRole($user, RoleEnum::SUPERADMIN)) {
            throw new CustomErrorException(Message::SUPERADMIN_PROTECTED, Response::HTTP_FORBIDDEN);
        }
    }

    /**
     * `leagues.admin_user_id` es obligatorio: primero hay que asignar otro administrador a cada liga.
     *
     * @throws CustomErrorException
     */
    private function guardNotLeagueAdministrator(User $user): void
    {
        $leagues = $this->accountRepository->administeredLeagues($user);

        if ($leagues->isNotEmpty()) {
            $message = Message::getMessageUserAdministersLeagues($leagues->count(), 'eliminar la cuenta');

            throw new CustomErrorException($message, Response::HTTP_UNPROCESSABLE_ENTITY, [
                'message' => $message,
                'leagues' => $this->leagueRows($leagues),
            ]);
        }
    }

    private function hasRole(User $user, RoleEnum $role): bool
    {
        return $user->loadMissing('roles')->roles->contains('id', $role->value);
    }

    /**
     * @param  Collection<int, League>  $leagues
     * @return list<array{id: int, name: string}>
     */
    private function leagueRows(Collection $leagues): array
    {
        return array_values($leagues->map(fn (League $league): array => ['id' => $league->id, 'name' => $league->name])->all());
    }

    /**
     * @param  Collection<int, Roster>  $rosters
     * @return list<array<string, mixed>>
     */
    private function rosterRows(Collection $rosters): array
    {
        return array_values($rosters->map(fn (Roster $roster): array => [
            'tournament' => $roster->tournament?->name,
            'league' => $roster->tournament?->league?->name,
            'team' => $roster->team?->name,
            'jersey_number' => $roster->jersey_number,
        ])->all());
    }
}
