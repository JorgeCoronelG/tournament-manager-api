<?php

namespace App\Contracts\Repositories;

use App\Core\Contracts\BaseRepositoryInterface;
use App\Models\League;
use App\Models\LeaguePlan;
use Illuminate\Database\Eloquent\Collection;

/**
 * @extends BaseRepositoryInterface<LeaguePlan>
 */
interface LeaguePlanRepositoryInterface extends BaseRepositoryInterface
{
    /**
     * Planes de la liga, por tope de equipos y antigüedad.
     *
     * @return Collection<int, LeaguePlan>
     */
    public function findByLeague(League $league): Collection;

    /**
     * @param  array<string, mixed>  $data
     */
    public function createForLeague(League $league, array $data, int $createdBy): LeaguePlan;

    public function updateQuantity(LeaguePlan $leaguePlan, int $quantity): LeaguePlan;

    public function deleteModel(LeaguePlan $leaguePlan): void;
}
