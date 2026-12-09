<?php

namespace App\Services;

use App\Contracts\Repositories\BillingPeriodRepositoryInterface;
use App\Contracts\Repositories\LeagueRepositoryInterface;
use App\Contracts\Repositories\TournamentRepositoryInterface;
use App\Contracts\Services\BillingPeriodSyncServiceInterface;
use App\Contracts\Services\BillingServiceInterface;
use App\Contracts\Services\SettingServiceInterface;
use App\Contracts\Services\TournamentBillingAccessServiceInterface;
use App\Core\Enum\BillingSort;
use App\Core\Enum\Message;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\TournamentStatus;
use App\Data\Billing\PeriodData;
use App\Exceptions\CustomErrorException;
use App\Helpers\BillingPeriodCalculator;
use App\Models\BillingPeriod;
use App\Models\Tournament;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\Response;

class BillingService implements BillingServiceInterface
{
    public function __construct(
        protected TournamentRepositoryInterface $tournamentRepository,
        protected BillingPeriodRepositoryInterface $billingPeriodRepository,
        protected BillingPeriodSyncServiceInterface $billingPeriodSync,
        protected LeagueRepositoryInterface $leagueRepository,
        protected TournamentBillingAccessServiceInterface $billingAccess,
        protected SettingServiceInterface $settings
    ) {}

    public function month(CarbonImmutable $month, ?int $leagueId, ?int $tournamentId, ?PaymentStatus $status, int $perPage, ?BillingSort $sort = null, string $direction = 'asc', bool $overdueOnly = false): array
    {
        $first = $month->startOfMonth();
        $last = $month->endOfMonth();

        // Red de seguridad por si el comando diario no ha corrido, solo para lo que se va a consultar.
        foreach ($this->tournamentRepository->findBillingCandidates($first, $last, $leagueId, $tournamentId) as $tournament) {
            $this->billingPeriodSync->syncTournament($tournament);
        }

        $graceDays = $this->settings->billingGraceDays();
        $startedUntil = $overdueOnly ? $this->billingAccess->overdueCutoff($graceDays) : null;

        $rows = $this->billingPeriodRepository->paginateStartingBetween($first, $last, $leagueId, $tournamentId, $status, $perPage, $sort, $direction, $startedUntil)
            ->through(function (BillingPeriod $stored) use ($graceDays): array {
                // Siempre existe: la llave foránea lo restringe y la consulta incluye los eliminados.
                /** @var Tournament $tournament */
                $tournament = $stored->tournament;

                $period = PeriodData::fromModel($stored);

                return ['tournament' => $tournament, 'period' => $period, ...$this->standing($period, $graceDays)];
            });

        return [
            'rows' => $rows,
            'totals' => $this->billingPeriodRepository->totalsStartingBetween($first, $last, $leagueId, $tournamentId, $status, $startedUntil),
        ];
    }

    public function upcomingCharges(?int $leagueId, ?int $tournamentId): array
    {
        $rows = [];

        foreach ($this->tournamentRepository->findActiveBillable($leagueId, $tournamentId) as $tournament) {
            foreach ($this->upcoming($tournament) as $period) {
                $rows[] = ['tournament' => $tournament, 'period' => $period];
            }
        }

        usort($rows, fn (array $a, array $b): int => [$a['period']->startsOn->toDateString(), $a['tournament']->league?->name, $a['tournament']->id]
            <=> [$b['period']->startsOn->toDateString(), $b['tournament']->league?->name, $b['tournament']->id]);

        return [
            'rows' => $rows,
            'totals' => [
                'total_amount' => round(array_sum(array_map(fn (array $row): float => $row['period']->amount, $rows)), 2),
                'count' => count($rows),
            ],
        ];
    }

    public function leagueUpcomingCharges(int $leagueId): array
    {
        $charges = $this->upcomingCharges($leagueId, null);

        usort($charges['rows'], fn (array $a, array $b): int => [$a['period']->startsOn->toDateString(), $a['tournament']->name, $a['tournament']->id]
            <=> [$b['period']->startsOn->toDateString(), $b['tournament']->name, $b['tournament']->id]);

        return $charges;
    }

    public function leagueOptions(): Collection
    {
        return $this->leagueRepository->findWithBillableTournaments();
    }

    public function tournamentOptions(int $leagueId): Collection
    {
        return $this->tournamentRepository->findBillableByLeague($leagueId);
    }

    public function tournament(Tournament $tournament): array
    {
        $this->billingPeriodSync->syncTournament($tournament);
        $periods = array_values($this->billingPeriodRepository->findByTournament($tournament->id)
            ->map(fn (BillingPeriod $period) => PeriodData::fromModel($period))
            ->all());

        if ($periods === [] && ! $tournament->isBillable()) {
            $undated = $tournament->status === TournamentStatus::FINISHED && $tournament->plan_name !== null;

            throw new CustomErrorException(
                $undated ? Message::BILLING_TOURNAMENT_WITHOUT_FINISH_DATE : Message::BILLING_TOURNAMENT_WITHOUT_PLAN,
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $graceDays = $this->settings->billingGraceDays();
        $standings = [];

        foreach ($periods as $period) {
            $standings[(int) $period->id] = $this->standing($period, $graceDays);
        }

        return [
            'tournament' => $tournament,
            'periods' => [...$periods, ...$this->upcoming($tournament)],
            'standings' => $standings,
            'billing_access' => $this->billingAccess->forTournament($tournament),
        ];
    }

    /**
     * Vencimiento de un periodo guardado, igual en Gestión y en el detalle del torneo.
     *
     * @return array{overdue: bool, blocked_from: string|null}
     */
    private function standing(PeriodData $period, int $graceDays): array
    {
        $pending = $period->paymentStatus === PaymentStatus::PENDING;

        return [
            'overdue' => $pending && $period->startsOn->toDateString() <= $this->billingAccess->overdueCutoff($graceDays)->toDateString(),
            'blocked_from' => $pending ? $this->billingAccess->blockedFrom($period->startsOn, $graceDays)->toDateString() : null,
        ];
    }

    /**
     * La vista previa del próximo periodo: se calcula, no se guarda.
     *
     * @return list<PeriodData>
     */
    private function upcoming(Tournament $tournament): array
    {
        if (! $tournament->isBillable()) {
            return [];
        }

        return array_values(array_filter(
            BillingPeriodCalculator::forTournament($tournament),
            fn (PeriodData $period) => $period->status === PeriodData::UPCOMING
        ));
    }
}
