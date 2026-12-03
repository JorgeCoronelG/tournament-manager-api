<?php

namespace App\Contracts\Repositories;

use App\Core\Classes\ListQuery;
use App\Core\Contracts\BaseRepositoryInterface;
use App\Models\Plan;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepositoryInterface<Plan>
 */
interface PlanRepositoryInterface extends BaseRepositoryInterface
{
    /**
     * Planes por tope de equipos y nombre. `search` filtra por nombre.
     *
     * @return LengthAwarePaginator<int, Plan>
     */
    public function paginateCatalog(ListQuery $query, ?string $search, ?bool $isActive): LengthAwarePaginator;

    /**
     * @return list<string>
     */
    public function names(): array;

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateModel(Plan $plan, array $data): Plan;

    public function updateStatus(Plan $plan, bool $isActive): Plan;
}
