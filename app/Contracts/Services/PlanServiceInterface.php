<?php

namespace App\Contracts\Services;

use App\Core\Classes\ListQuery;
use App\Core\Contracts\BaseServiceInterface;
use App\Data\Plans\PlanData;
use App\Exceptions\CustomErrorException;
use App\Models\Plan;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseServiceInterface<Plan>
 */
interface PlanServiceInterface extends BaseServiceInterface
{
    /**
     * @return LengthAwarePaginator<int, Plan>
     */
    public function paginateCatalog(ListQuery $query, ?string $search, ?bool $isActive): LengthAwarePaginator;

    /**
     * El plan nace activo. Requiere nombre, tope y precio.
     */
    public function createPlan(PlanData $data): Plan;

    /**
     * Con el plan en uso solo cambia el nombre; tope y precio omitidos conservan su valor.
     *
     * @throws CustomErrorException
     */
    public function updatePlan(Plan $plan, PlanData $data): Plan;

    public function changeStatus(Plan $plan, bool $isActive): Plan;

    /**
     * Plan nuevo y activo con el mismo tope y precio; sin `$name` se llama «<nombre> (copia)», numerado si ya existe.
     */
    public function duplicate(Plan $plan, ?string $name): Plan;
}
