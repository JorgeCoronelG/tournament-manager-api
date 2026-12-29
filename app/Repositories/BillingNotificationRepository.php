<?php

namespace App\Repositories;

use App\Contracts\Repositories\BillingNotificationRepositoryInterface;
use App\Core\BaseRepository;
use App\Core\Enum\BillingNotificationType;
use App\Models\BillingNotification;
use App\Models\Tournament;
use Illuminate\Database\Eloquent\Builder;

/**
 * @extends BaseRepository<BillingNotification>
 */
class BillingNotificationRepository extends BaseRepository implements BillingNotificationRepositoryInterface
{
    public function __construct(BillingNotification $entity)
    {
        parent::__construct($entity);
    }

    public function isClaimed(BillingNotificationType $type, Tournament $tournament, int $periodNumber): bool
    {
        return $this->notice($type, $tournament, $periodNumber)->exists();
    }

    public function claim(BillingNotificationType $type, Tournament $tournament, int $periodNumber): bool
    {
        $now = now();

        // El índice único decide: si otra ejecución ya lo apartó, la fila se omite sin error.
        return $this->entity->newQuery()->insertOrIgnore([
            'tournament_id' => $tournament->id,
            'league_id' => $tournament->league_id,
            'period_number' => $periodNumber,
            'type' => $type->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;
    }

    public function markSent(BillingNotificationType $type, Tournament $tournament, int $periodNumber): void
    {
        $this->notice($type, $tournament, $periodNumber)->update(['sent_at' => now()]);
    }

    public function release(BillingNotificationType $type, Tournament $tournament, int $periodNumber): void
    {
        $this->notice($type, $tournament, $periodNumber)->whereNull('sent_at')->delete();
    }

    /**
     * @return Builder<BillingNotification>
     */
    private function notice(BillingNotificationType $type, Tournament $tournament, int $periodNumber): Builder
    {
        return $this->entity->newQuery()
            ->where('tournament_id', $tournament->id)
            ->where('period_number', $periodNumber)
            ->where('type', $type->value);
    }
}
