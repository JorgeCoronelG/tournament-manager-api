<?php

namespace App\Repositories;

use App\Contracts\Repositories\DiscountRepositoryInterface;
use App\Core\BaseRepository;
use App\Core\Classes\ListQuery;
use App\Models\Discount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepository<Discount>
 */
class DiscountRepository extends BaseRepository implements DiscountRepositoryInterface
{
    public function __construct(Discount $entity)
    {
        parent::__construct($entity);
    }

    public function paginateCatalog(ListQuery $query, ?string $search, ?bool $isActive): LengthAwarePaginator
    {
        return $this->entity->newQuery()
            ->withCount(['leaguePlans', 'tournaments'])
            ->when($search !== null, fn (Builder $builder) => $builder->where('name', 'LIKE', "%{$search}%"))
            ->when($isActive !== null, fn (Builder $builder) => $builder->where('is_active', $isActive))
            ->orderBy('name')
            ->paginate($query->perPage)
            ->withQueryString();
    }

    public function names(): array
    {
        return array_values($this->entity->newQuery()->get(['name'])->map(fn (Discount $discount) => $discount->name)->all());
    }

    public function updateModel(Discount $discount, array $data): Discount
    {
        $discount->fill($data);
        $discount->saveOrFail();

        return $discount;
    }

    public function updateStatus(Discount $discount, bool $isActive): Discount
    {
        $discount->forceFill(['is_active' => $isActive]);
        $discount->saveOrFail();

        return $discount;
    }
}
