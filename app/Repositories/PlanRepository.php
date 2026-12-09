<?php

namespace App\Repositories;

use App\Contracts\Repositories\PlanRepositoryInterface;
use App\Core\BaseRepository;
use App\Core\Classes\ListQuery;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepository<Plan>
 */
class PlanRepository extends BaseRepository implements PlanRepositoryInterface
{
    public function __construct(Plan $entity)
    {
        parent::__construct($entity);
    }

    public function paginateCatalog(ListQuery $query, ?string $search, ?bool $isActive): LengthAwarePaginator
    {
        return $this->entity->newQuery()
            ->withLeaguesCount()
            ->withCount('tournaments')
            ->when($search !== null, fn (Builder $builder) => $builder->where('name', 'LIKE', "%{$search}%"))
            ->when($isActive !== null, fn (Builder $builder) => $builder->where('is_active', $isActive))
            ->orderBy('max_teams')
            ->orderBy('name')
            ->paginate($query->perPage)
            ->withQueryString();
    }

    public function names(): array
    {
        return array_values($this->entity->newQuery()->get(['name'])->map(fn (Plan $plan) => $plan->name)->all());
    }

    public function updateModel(Plan $plan, array $data): Plan
    {
        $plan->fill($data);
        $plan->saveOrFail();

        return $plan;
    }

    public function updateStatus(Plan $plan, bool $isActive): Plan
    {
        $plan->forceFill(['is_active' => $isActive]);
        $plan->saveOrFail();

        return $plan;
    }
}
