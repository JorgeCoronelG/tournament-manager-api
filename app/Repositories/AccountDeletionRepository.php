<?php

namespace App\Repositories;

use App\Contracts\Repositories\AccountDeletionRepositoryInterface;
use App\Core\Enum\BlockedIdentityReason;
use App\Core\Enum\LeagueRefereeStatus;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\SanctionStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\LeagueReferee;
use App\Models\Player;
use App\Models\PlayerLeagueBan;
use App\Models\Roster;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AccountDeletionRepository implements AccountDeletionRepositoryInterface
{
    public function lockUser(int $userId): User
    {
        $user = User::query()->lockForUpdate()->findOrFail($userId);
        // El mismo bloqueo que usa una solicitud de plantilla: no entra una nueva mientras se elimina.
        Player::query()->where('user_id', $userId)->lockForUpdate()->first();

        return $user;
    }

    public function administeredLeagues(User $user): Collection
    {
        return League::query()->where('admin_user_id', $user->id)->orderBy('name')->orderBy('id')->get();
    }

    public function tournamentsWithOpenBilling(Collection $leagues): Collection
    {
        $pending = fn (Builder $periods) => $periods->where('payment_status', PaymentStatus::PENDING);
        $open = fn (Builder $periods) => $periods->whereDate('ends_on', '>=', now()->toDateString());

        return Tournament::query()
            ->whereIn('league_id', $leagues->modelKeys())
            ->where(fn (Builder $billing) => $billing->whereHas('billingPeriods', $pending)->orWhereHas('billingPeriods', $open))
            ->withCount(['billingPeriods as pending_periods' => $pending, 'billingPeriods as open_periods' => $open])
            ->with('league')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function retainedRosters(User $user): Collection
    {
        return $this->activeRosters($user, [TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS]);
    }

    public function releasableRosters(User $user): Collection
    {
        return $this->activeRosters($user, [TournamentStatus::PLANNING]);
    }

    public function countPendingRequests(User $user): int
    {
        return $this->pendingRequests($user)->count();
    }

    public function managedTeams(User $user): Collection
    {
        return Team::query()->where('manager_user_id', $user->id)->with('league.admin')->orderBy('name')->orderBy('id')->get();
    }

    public function upcomingMatches(User $user): Collection
    {
        return GameMatch::query()
            ->where('referee_user_id', $user->id)
            ->where('status', MatchStatus::SCHEDULED)
            ->where(fn (Builder $date) => $date->whereNull('match_datetime')->orWhere('match_datetime', '>=', now()))
            ->whereHas('tournament')
            ->with([
                'tournament.league.admin',
                'home' => fn ($registration) => $registration->withTrashed()->with('team'),
                'away' => fn ($registration) => $registration->withTrashed()->with('team'),
            ])
            ->orderByRaw('match_datetime is null, match_datetime')
            ->orderBy('id')
            ->get();
    }

    public function activePenalties(User $user): array
    {
        $playerIds = Player::query()->withTrashed()->where('user_id', $user->id)->select('id');

        $bans = PlayerLeagueBan::query()
            ->whereIn('player_id', $playerIds)
            ->whereNull('lifted_at')
            ->distinct()
            ->pluck('league_id');

        $sanctions = DB::table('sanctions')
            ->join('tournaments', 'tournaments.id', '=', 'sanctions.tournament_id')
            ->whereIn('sanctions.player_id', $playerIds)
            ->where('sanctions.status', SanctionStatus::ACTIVE->value)
            ->whereNull('sanctions.deleted_at')
            ->distinct()
            ->pluck('tournaments.league_id');

        $penalties = [];

        foreach ($bans as $leagueId) {
            $penalties[] = ['league_id' => self::int($leagueId), 'reason' => BlockedIdentityReason::BAN];
        }

        foreach ($sanctions as $leagueId) {
            $penalties[] = ['league_id' => self::int($leagueId), 'reason' => BlockedIdentityReason::SANCTION];
        }

        return $penalties;
    }

    public function releaseRosters(Collection $rosters): void
    {
        Roster::query()->whereKey($rosters->modelKeys())->update(['status' => RosterStatus::RELEASED]);
    }

    public function cancelPendingRequests(User $user): void
    {
        $this->pendingRequests($user)->update(['status' => RosterStatus::CANCELLED, 'responded_at' => now()]);
    }

    public function clearManager(Collection $teams): void
    {
        Team::query()->whereKey($teams->modelKeys())->update(['manager_user_id' => null]);
    }

    public function clearReferee(Collection $matches): void
    {
        GameMatch::query()->whereKey($matches->modelKeys())->update(['referee_user_id' => null]);
    }

    public function deactivateReferee(User $user): void
    {
        LeagueReferee::query()->where('user_id', $user->id)->update(['status' => LeagueRefereeStatus::INACTIVE]);
    }

    public function anonymize(User $user): void
    {
        // La rama se conserva: las estadísticas la usan.
        Player::query()->withTrashed()->where('user_id', $user->id)->update([
            'birth_date' => null,
            'qr_code' => 'deleted-'.Str::random(48),
        ]);

        $user->forceFill([
            'first_name' => 'Usuario',
            'last_name' => 'eliminado',
            'email' => "deleted-{$user->id}@deleted.invalid",
            'phone' => null,
            'user_code' => null,
            'password' => Str::random(64),
            'remember_token' => null,
            'photo_url' => null,
            'photo_changed_at' => null,
            'is_active' => false,
        ])->saveOrFail();

        $user->delete();
    }

    /**
     * @param  list<TournamentStatus>  $statuses
     * @return Collection<int, Roster>
     */
    private function activeRosters(User $user, array $statuses): Collection
    {
        return Roster::query()
            ->where('status', RosterStatus::ACTIVE)
            ->whereHas('player', fn (Builder $player) => $player->where('user_id', $user->id))
            ->whereHas('tournament', fn (Builder $tournament) => $tournament->whereIn('status', $statuses))
            ->with(['tournament.league', 'team'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Builder<Roster>
     */
    private function pendingRequests(User $user): Builder
    {
        return Roster::query()
            ->where('status', RosterStatus::PENDING)
            ->where(fn (Builder $mine) => $mine
                ->where('requested_by_user_id', $user->id)
                ->orWhereHas('player', fn (Builder $player) => $player->where('user_id', $user->id)));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
