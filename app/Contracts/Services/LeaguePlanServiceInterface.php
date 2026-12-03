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
     * Asigna un plan activo a la liga copiando su nombre, tope y precio.
     *
     * @throws CustomErrorException
     */
    public function assign(League $league, int $planId, int $quantity, User $actor): LeaguePlan;

    /**
     * @throws CustomErrorException
     */
    public function changeQuantity(LeaguePlan $leaguePlan, int $quantity): LeaguePlan;

    /**
     * @throws CustomErrorException
     */
    public function remove(LeaguePlan $leaguePlan): void;
}
