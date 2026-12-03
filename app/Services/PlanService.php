<?php

namespace App\Services;

use App\Contracts\Repositories\PlanRepositoryInterface;
use App\Contracts\Services\PlanServiceInterface;
use App\Core\BaseService;
use App\Core\Classes\ListQuery;
use App\Core\Enum\Message;
use App\Data\Plans\PlanData;
use App\Exceptions\CustomErrorException;
use App\Helpers\Names;
use App\Models\Plan;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\Response;

/**
 * @extends BaseService<Plan>
 */
class PlanService extends BaseService implements PlanServiceInterface
{
    public function __construct(protected PlanRepositoryInterface $planRepository)
    {
        parent::__construct($planRepository);
    }

    public function paginateCatalog(ListQuery $query, ?string $search, ?bool $isActive): LengthAwarePaginator
    {
        return $this->planRepository->paginateCatalog($query, $search, $isActive);
    }

    public function createPlan(PlanData $data): Plan
    {
        return $this->planRepository->create($data->toArray());
    }

    public function updatePlan(Plan $plan, PlanData $data): Plan
    {
        $changesTerms = ($data->max_teams !== null && $data->max_teams !== $plan->max_teams)
            || ($data->monthly_price !== null && round($data->monthly_price, 2) !== round($plan->monthly_price, 2));

        if ($changesTerms && $plan->isInUse()) {
            throw new CustomErrorException(Message::PLAN_IN_USE_LOCKED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->planRepository->updateModel($plan, array_filter($data->toArray(), fn (mixed $value) => $value !== null));
    }

    public function changeStatus(Plan $plan, bool $isActive): Plan
    {
        return $this->planRepository->updateStatus($plan, $isActive);
    }

    public function duplicate(Plan $plan, ?string $name): Plan
    {
        return $this->planRepository->create([
            'name' => $name ?? $this->copyName($plan->name),
            'max_teams' => $plan->max_teams,
            'monthly_price' => $plan->monthly_price,
        ]);
    }

    /**
     * Primer «(copia)», «(copia 2)»... libre; el nombre original se recorta si no cabe con el sufijo.
     */
    private function copyName(string $original): string
    {
        $existing = $this->planRepository->names();
        $number = 1;

        do {
            $suffix = $number === 1 ? ' (copia)' : " (copia {$number})";
            $name = rtrim(mb_substr($original, 0, Plan::NAME_MAX_LENGTH - mb_strlen($suffix))).$suffix;
            $number++;
        } while (Names::anyMatches($existing, $name));

        return $name;
    }
}
