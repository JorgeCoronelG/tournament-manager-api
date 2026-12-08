<?php

namespace App\Services;

use App\Contracts\Repositories\BillingPeriodRepositoryInterface;
use App\Contracts\Services\SettingServiceInterface;
use App\Contracts\Services\TournamentBillingAccessServiceInterface;
use App\Core\Enum\BillingAccessState;
use App\Core\Enum\Message;
use App\Data\Billing\BillingAccessData;
use App\Exceptions\CustomErrorException;
use App\Models\Tournament;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpFoundation\Response;

class TournamentBillingAccessService implements TournamentBillingAccessServiceInterface
{
    private const ERROR_CODE = 'billing_overdue';

    public function __construct(
        protected BillingPeriodRepositoryInterface $billingPeriodRepository,
        protected SettingServiceInterface $settings
    ) {}

    public function forTournament(Tournament $tournament): BillingAccessData
    {
        $oldest = $this->billingPeriodRepository->oldestPendingStartByTournament([$tournament->id]);

        return $this->access($oldest[$tournament->id] ?? null, $this->settings->billingGraceDays());
    }

    public function attach(array $tournaments): void
    {
        $oldest = $this->billingPeriodRepository->oldestPendingStartByTournament(
            array_values(array_map(fn (Tournament $tournament) => $tournament->id, $tournaments))
        );
        $graceDays = $this->settings->billingGraceDays();

        foreach ($tournaments as $tournament) {
            $tournament->setRelation('billingAccess', $this->access($oldest[$tournament->id] ?? null, $graceDays));
        }
    }

    public function forLeague(int $leagueId): array
    {
        $graceDays = $this->settings->billingGraceDays();
        $tournaments = [];
        $state = BillingAccessState::OK;

        // Ya vienen ordenados por el pendiente más antiguo, que es el mismo orden de blocked_from.
        foreach ($this->billingPeriodRepository->oldestPendingByLeague($leagueId) as $row) {
            $access = $this->access($row['starts_on'], $graceDays);
            $tournaments[] = ['id' => $row['id'], 'name' => $row['name'], 'access' => $access];
            $state = $state === BillingAccessState::SUSPENDED ? $state : $access->state;
        }

        return ['state' => $state, 'tournaments' => $tournaments, 'grace_days' => $graceDays, 'contact' => $this->settings->billingContact()];
    }

    public function assertNotSuspended(Tournament $tournament): void
    {
        $access = $this->forTournament($tournament);

        if ($access->isSuspended()) {
            $this->reject(Message::BILLING_TOURNAMENT_SUSPENDED, $tournament->id, $access);
        }
    }

    public function assertNoneSuspended(array $tournaments): void
    {
        $this->attach($tournaments);

        foreach ($tournaments as $tournament) {
            $access = $tournament->getRelation('billingAccess');

            if ($access instanceof BillingAccessData && $access->isSuspended()) {
                $this->reject(Message::BILLING_TOURNAMENT_SUSPENDED, $tournament->id, $access);
            }
        }
    }

    public function assertLeagueCanActivate(int $leagueId): void
    {
        foreach ($this->forLeague($leagueId)['tournaments'] as $tournament) {
            if ($tournament['access']->isSuspended()) {
                $this->reject(Message::getMessageBillingOverdueActivation($tournament['name']), $tournament['id'], $tournament['access']);
            }
        }
    }

    public function blockedFrom(CarbonImmutable $startsOn, int $graceDays): CarbonImmutable
    {
        return $startsOn->startOfDay()->addDays($graceDays + 1);
    }

    public function overdueCutoff(int $graceDays): CarbonImmutable
    {
        return CarbonImmutable::today()->subDays($graceDays + 1);
    }

    private function access(?CarbonImmutable $oldestPending, int $graceDays): BillingAccessData
    {
        if ($oldestPending === null) {
            return new BillingAccessData(BillingAccessState::OK, null, $graceDays);
        }

        $blockedFrom = $this->blockedFrom($oldestPending, $graceDays);
        $state = CarbonImmutable::today()->lt($blockedFrom) ? BillingAccessState::GRACE : BillingAccessState::SUSPENDED;

        return new BillingAccessData($state, $blockedFrom, $graceDays);
    }

    private function reject(string $message, int $tournamentId, BillingAccessData $access): never
    {
        throw new CustomErrorException($message, Response::HTTP_FORBIDDEN, [
            'code' => self::ERROR_CODE,
            'message' => $message,
            'tournament_id' => $tournamentId,
            'blocked_from' => $access->blockedFrom?->toDateString(),
            'contact' => $this->settings->billingContact(),
        ]);
    }
}
