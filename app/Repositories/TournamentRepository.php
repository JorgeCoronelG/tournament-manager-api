<?php

namespace App\Repositories;

use App\Contracts\Repositories\TournamentRepositoryInterface;
use App\Core\BaseRepository;
use App\Core\Classes\ListQuery;
use App\Core\Enum\RegistrationStatus;
use App\Core\Enum\TeamStatus;
use App\Core\Enum\TournamentGender;
use App\Core\Enum\TournamentGroupType;
use App\Core\Enum\TournamentStatus;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\Tournament;
use App\Models\TournamentGroup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * @extends BaseRepository<Tournament>
 */
class TournamentRepository extends BaseRepository implements TournamentRepositoryInterface
{
    public function __construct(Tournament $entity)
    {
        parent::__construct($entity);
    }

    public function paginateByLeague(
        int $leagueId,
        ListQuery $query,
        ?string $search,
        ?TournamentGender $gender,
        array $statuses = [],
        array $excludeStatuses = []
    ): LengthAwarePaginator {
        return $this->entity->newQuery()
            ->where('league_id', $leagueId)
            ->filter($query->filters)
            ->when($search !== null, fn (Builder $builder) => $builder->where('name', 'LIKE', "%{$search}%"))
            ->when($gender !== null, fn (Builder $builder) => $builder->where('gender', $gender))
            ->when($statuses !== [], fn (Builder $builder) => $builder->whereIn('status', $statuses))
            ->when($excludeStatuses !== [], fn (Builder $builder) => $builder->whereNotIn('status', $excludeStatuses))
            ->applySort($query->sort)
            ->orderByDesc('id')
            ->paginate($query->perPage)
            ->withQueryString();
    }

    public function paginateHistory(int $leagueId, ?string $search, ?int $year, int $perPage): LengthAwarePaginator
    {
        $endDate = DB::table('matches')
            ->selectRaw('MAX(COALESCE(DATE(match_datetime), scheduled_date))')
            ->whereColumn('matches.tournament_id', 'tournaments.id')
            ->where('matches.status', '!=', 'cancelled')
            ->whereNull('matches.deleted_at');

        return $this->entity->newQuery()
            ->where('league_id', $leagueId)
            ->where('status', TournamentStatus::FINISHED)
            ->when($search !== null, fn (Builder $builder) => $builder->where('name', 'LIKE', "%{$search}%"))
            ->when($year !== null, fn (Builder $builder) => $builder->whereYear('start_date', $year))
            ->addSelect(['tournaments.*', 'end_date' => $endDate])
            ->withCount([
                'registrations as teams_count' => fn (Builder $builder) => $builder->where('status', RegistrationStatus::ACTIVE),
                'groups as playoffs_count' => fn (Builder $builder) => $builder->where('type', TournamentGroupType::PLAYOFF),
            ])
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function historyYears(int $leagueId): array
    {
        $years = [];

        foreach ($this->entity->newQuery()->where('league_id', $leagueId)->where('status', TournamentStatus::FINISHED)->get(['id', 'start_date']) as $tournament) {
            $years[(int) $tournament->start_date->format('Y')] = true;
        }

        $years = array_keys($years);
        rsort($years);

        return $years;
    }

    public function countByLeagueExceptStatus(int $leagueId, TournamentStatus $status): int
    {
        return $this->entity->newQuery()
            ->where('league_id', $leagueId)
            ->where('status', '!=', $status)
            ->count();
    }

    public function lockLeague(int $leagueId): League
    {
        return League::query()->lockForUpdate()->findOrFail($leagueId);
    }

    public function usageByLeague(int $leagueId): Collection
    {
        return $this->entity->newQuery()
            ->where('league_id', $leagueId)
            ->whereIn('status', [TournamentStatus::PLANNING, TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS])
            ->withCount(['registrations as active_registrations' => fn (Builder $builder) => $builder
                ->where('status', RegistrationStatus::ACTIVE)
                ->whereDoesntHave('team', fn (Builder $team) => $team->where('status', TeamStatus::BANNED))])
            ->orderBy('id')
            ->get();
    }

    public function countByLeagueAndStatuses(int $leagueId, array $statuses): int
    {
        return $this->entity->newQuery()
            ->where('league_id', $leagueId)
            ->whereIn('status', $statuses)
            ->count();
    }

    public function createInLeague(int $leagueId, array $data): Tournament
    {
        $tournament = $this->entity->newInstance($data);
        $tournament->forceFill(['league_id' => $leagueId, 'status' => TournamentStatus::PLANNING]);
        $tournament->saveOrFail();

        return $tournament;
    }

    public function createRegularStageGroup(Tournament $tournament): TournamentGroup
    {
        $group = new TournamentGroup;
        $group->forceFill([
            'tournament_id' => $tournament->id,
            'name' => TournamentGroup::DEFAULT_NAME,
            'type' => TournamentGroupType::REGULAR_STAGE,
        ]);
        $group->saveOrFail();

        return $group;
    }

    public function updateModel(Tournament $tournament, array $data): Tournament
    {
        $tournament->fill($data);
        $tournament->saveOrFail();

        return $tournament;
    }

    public function updateStatus(Tournament $tournament, TournamentStatus $status): Tournament
    {
        $tournament->forceFill(['status' => $status]);
        $tournament->saveOrFail();

        return $tournament;
    }

    public function activateWithPlan(Tournament $tournament, LeaguePlan $leaguePlan, bool $withDiscount = false): Tournament
    {
        $tournament->forceFill([
            'status' => TournamentStatus::IN_PROGRESS,
            'league_plan_id' => $leaguePlan->id,
            'plan_id' => $leaguePlan->plan_id,
            'plan_name' => $leaguePlan->plan_name,
            'max_teams' => $leaguePlan->max_teams,
            'monthly_price' => $leaguePlan->monthly_price,
            'discount_id' => $withDiscount ? $leaguePlan->discount_id : null,
            'discount_name' => $withDiscount ? $leaguePlan->discount_name : null,
            'discount_percentage' => $withDiscount ? $leaguePlan->discount_percentage : null,
            'discount_duration_type' => $withDiscount ? $leaguePlan->discount_duration_type : null,
            'discount_duration_months' => $withDiscount ? $leaguePlan->discount_duration_months : null,
        ]);
        $tournament->saveOrFail();

        return $tournament;
    }

    public function findBillingCandidates(CarbonImmutable $from, CarbonImmutable $to, ?int $leagueId, ?int $tournamentId = null): Collection
    {
        return $this->billableQuery($from)
            // Una liga eliminada conserva lo facturable de sus torneos.
            ->with(['league' => fn (Relation $league) => $league->withoutGlobalScope(SoftDeletingScope::class)])
            ->whereDate('start_date', '<=', $to->toDateString())
            ->when($leagueId !== null, fn (Builder $query) => $query->where('league_id', $leagueId))
            ->when($tournamentId !== null, fn (Builder $query) => $query->whereKey($tournamentId))
            ->get();
    }

    public function findActiveBillable(?int $leagueId, ?int $tournamentId): Collection
    {
        return $this->billableQuery(null)
            ->whereIn('status', [TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS])
            ->with(['league' => fn (Relation $league) => $league->withoutGlobalScope(SoftDeletingScope::class)])
            ->when($leagueId !== null, fn (Builder $query) => $query->where('league_id', $leagueId))
            ->when($tournamentId !== null, fn (Builder $query) => $query->whereKey($tournamentId))
            ->get();
    }

    public function findBillableByLeague(int $leagueId): Collection
    {
        return $this->billableQuery(null)
            ->without('billingPeriods')
            ->where('league_id', $leagueId)
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    public function findBillable(): Collection
    {
        return $this->billableQuery(null)->get();
    }

    /**
     * Torneos facturables con sus periodos guardados; con `$finishedFrom`, los finalizados solo desde esa fecha.
     *
     * @return Builder<Tournament>
     */
    private function billableQuery(?CarbonImmutable $finishedFrom): Builder
    {
        return $this->entity->newQuery()
            ->with('billingPeriods')
            ->billable($finishedFrom);
    }
}
