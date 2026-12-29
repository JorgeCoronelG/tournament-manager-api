<?php

namespace App\Contracts\Repositories;

use App\Core\Contracts\BaseRepositoryInterface;
use App\Core\Enum\BillingNotificationType;
use App\Models\BillingNotification;
use App\Models\Tournament;

/**
 * @extends BaseRepositoryInterface<BillingNotification>
 */
interface BillingNotificationRepositoryInterface extends BaseRepositoryInterface
{
    public function isClaimed(BillingNotificationType $type, Tournament $tournament, int $periodNumber): bool;

    /**
     * Aparta el aviso antes de enviarlo. false si ya estaba apartado o enviado: no hay que mandarlo.
     */
    public function claim(BillingNotificationType $type, Tournament $tournament, int $periodNumber): bool;

    public function markSent(BillingNotificationType $type, Tournament $tournament, int $periodNumber): void;

    /**
     * Libera un aviso apartado cuyo envío falló, para que la siguiente ejecución lo reintente.
     */
    public function release(BillingNotificationType $type, Tournament $tournament, int $periodNumber): void;
}
