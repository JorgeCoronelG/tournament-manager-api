<?php

namespace App\Contracts\Services;

use App\Core\Contracts\BaseServiceInterface;
use App\Exceptions\CustomErrorException;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * @extends BaseServiceInterface<LeaguePlan>
 */
interface LeaguePlanServiceInterface extends BaseServiceInterface
{
    /**
     * @return Collection<int, LeaguePlan>
     */
    public function findByLeague(League $league): Collection;

    /**
     * Asigna un plan activo a la liga copiando su nombre, tope y precio y, si se indica, las condiciones de un
     * descuento activo.
     *
     * @throws CustomErrorException
     */
    public function assign(League $league, int $planId, int $quantity, User $actor, ?int $discountId = null): LeaguePlan;

    /**
     * Cambia la cantidad (null la conserva) y, con `$changeDiscount`, el descuento (null lo quita). Reenviar el mismo
     * descuento no cambia nada; uno distinto reinicia los usos. Los torneos ya activados no cambian.
     *
     * @throws CustomErrorException
     */
    public function change(LeaguePlan $leaguePlan, ?int $quantity, bool $changeDiscount, ?int $discountId): LeaguePlan;

    /**
     * @throws CustomErrorException
     */
    public function remove(LeaguePlan $leaguePlan): void;
}
