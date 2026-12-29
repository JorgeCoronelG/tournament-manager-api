<?php

namespace App\Services;

use App\Contracts\Repositories\BillingNotificationRepositoryInterface;
use App\Contracts\Repositories\BillingPeriodRepositoryInterface;
use App\Contracts\Services\BillingNotificationServiceInterface;
use App\Contracts\Services\BillingServiceInterface;
use App\Contracts\Services\SettingServiceInterface;
use App\Contracts\Services\TournamentBillingAccessServiceInterface;
use App\Core\Enum\BillingNotificationType;
use App\Data\Billing\BillingAccessData;
use App\Data\Billing\BillingNoticeData;
use App\Data\Billing\PeriodData;
use App\Models\League;
use App\Models\Tournament;
use App\Models\User;
use App\Notifications\BillingGraceStartedNotification;
use App\Notifications\BillingTournamentBlockedNotification;
use App\Notifications\BillingUpcomingNotification;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

class BillingNotificationService implements BillingNotificationServiceInterface
{
    private const DEFAULT_CONTACT = 'contacto@veltosports.com';

    public function __construct(
        protected BillingServiceInterface $billing,
        protected BillingPeriodRepositoryInterface $billingPeriodRepository,
        protected BillingNotificationRepositoryInterface $billingNotificationRepository,
        protected TournamentBillingAccessServiceInterface $billingAccess,
        protected SettingServiceInterface $settings
    ) {}

    public function upcoming(bool $dryRun = false): array
    {
        $startsOn = CarbonImmutable::today()->addDays($this->settings->billingReminderDays())->toDateString();
        $notices = [];

        foreach ($this->billing->upcomingCharges(null, null)['rows'] as ['tournament' => $tournament, 'period' => $period]) {
            if ($period->startsOn->toDateString() === $startsOn && $period->amount > 0) {
                $notices[] = new BillingNoticeData($tournament, $period);
            }
        }

        return $this->send(
            BillingNotificationType::UPCOMING,
            $notices,
            fn (League $league, array $notices) => new BillingUpcomingNotification($league, $notices),
            $dryRun
        );
    }

    public function graceStarted(bool $dryRun = false): array
    {
        $contact = $this->contact();

        return $this->send(
            BillingNotificationType::GRACE_STARTED,
            $this->pendingStartingOn(CarbonImmutable::today()),
            fn (League $league, array $notices) => new BillingGraceStartedNotification($league, $notices, $contact),
            $dryRun
        );
    }

    public function blocked(bool $dryRun = false): array
    {
        $today = CarbonImmutable::today()->toDateString();
        $contact = $this->contact();

        // Si debe un periodo anterior, el torneo ya estaba suspendido: hoy no cambia nada.
        $notices = array_values(array_filter(
            $this->pendingStartingOn($this->billingAccess->overdueCutoff($this->settings->billingGraceDays())),
            fn (BillingNoticeData $notice) => $notice->blockedFrom?->toDateString() === $today
        ));

        return $this->send(
            BillingNotificationType::BLOCKED,
            $notices,
            fn (League $league, array $notices) => new BillingTournamentBlockedNotification($league, $notices, $contact),
            $dryRun
        );
    }

    /**
     * El contacto guardado o, si no hay o está en blanco, el correo general de Velto.
     */
    private function contact(): string
    {
        $contact = trim((string) $this->settings->billingContact());

        return $contact === '' ? self::DEFAULT_CONTACT : $contact;
    }

    /**
     * @return list<BillingNoticeData>
     */
    private function pendingStartingOn(CarbonImmutable $date): array
    {
        $tournaments = [];
        $periods = [];

        foreach ($this->billingPeriodRepository->findPendingStartingOn($date) as $period) {
            if ($period->tournament !== null) {
                $tournaments[] = $period->tournament;
                $periods[] = PeriodData::fromModel($period);
            }
        }

        $this->billingAccess->attach($tournaments);

        return array_map(function (Tournament $tournament, PeriodData $period): BillingNoticeData {
            /** @var BillingAccessData $access */
            $access = $tournament->getRelation('billingAccess');

            return new BillingNoticeData($tournament, $period, $access->blockedFrom, $access->isSuspended());
        }, $tournaments, $periods);
    }

    /**
     * Un correo por liga. El fallo de una se reporta y no detiene a las demás.
     *
     * @param  list<BillingNoticeData>  $notices
     * @param  Closure(League, non-empty-list<BillingNoticeData>): Notification  $notification
     * @return array{sent: int, skipped: int, failed: int, details: list<string>}
     */
    private function send(BillingNotificationType $type, array $notices, Closure $notification, bool $dryRun): array
    {
        $result = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'details' => []];

        if (! in_array($type, $this->settings->billingNotificationTypes(), true)) {
            return $result;
        }

        $byLeague = [];

        foreach ($notices as $notice) {
            $byLeague[$notice->tournament->league_id][] = $notice;
        }

        foreach ($byLeague as $leagueId => $leagueNotices) {
            $league = $leagueNotices[0]->tournament->league;
            $admin = $league?->loadMissing('admin')->admin;

            if ($league === null || $league->trashed() || $admin === null || blank($admin->email)) {
                Log::warning("billing:notify: la liga {$leagueId} no tiene a quién avisar ({$type->value}).");
                $result['skipped']++;

                continue;
            }

            try {
                $sent = $dryRun
                    ? $this->unclaimed($type, $leagueNotices)
                    : $this->deliver($type, $leagueNotices, $admin, fn (array $claimed) => $notification($league, $claimed));
            } catch (Throwable $e) {
                report($e);
                $result['failed']++;

                continue;
            }

            if ($sent === []) {
                $result['skipped']++;

                continue;
            }

            $result['sent']++;
            $names = implode(', ', array_map(fn (BillingNoticeData $notice) => $notice->tournament->name, $sent));
            $result['details'][] = "{$type->value}: {$league->name} ({$names})";
        }

        return $result;
    }

    /**
     * Aparta, envía y confirma. Si el correo falla se libera lo apartado, para reintentarlo en la siguiente ejecución.
     *
     * @param  list<BillingNoticeData>  $notices
     * @param  Closure(non-empty-list<BillingNoticeData>): Notification  $notification
     * @return list<BillingNoticeData> Los que iban en el correo; vacío si ya se habían avisado todos.
     */
    private function deliver(BillingNotificationType $type, array $notices, User $admin, Closure $notification): array
    {
        $claimed = [];

        try {
            foreach ($notices as $notice) {
                if ($this->billingNotificationRepository->claim($type, $notice->tournament, $notice->period->number)) {
                    $claimed[] = $notice;
                }
            }

            if ($claimed === []) {
                return [];
            }

            $admin->notify($notification($claimed));
        } catch (Throwable $e) {
            foreach ($claimed as $notice) {
                $this->billingNotificationRepository->release($type, $notice->tournament, $notice->period->number);
            }

            throw $e;
        }

        // Fuera del try: el correo ya salió y un fallo aquí no debe liberarlo.
        foreach ($claimed as $notice) {
            $this->billingNotificationRepository->markSent($type, $notice->tournament, $notice->period->number);
        }

        return $claimed;
    }

    /**
     * @param  list<BillingNoticeData>  $notices
     * @return list<BillingNoticeData>
     */
    private function unclaimed(BillingNotificationType $type, array $notices): array
    {
        return array_values(array_filter(
            $notices,
            fn (BillingNoticeData $notice) => ! $this->billingNotificationRepository->isClaimed($type, $notice->tournament, $notice->period->number)
        ));
    }
}
