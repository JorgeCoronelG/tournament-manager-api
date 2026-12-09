<?php

namespace App\Contracts\Repositories;

use App\Core\Classes\ListQuery;
use App\Core\Contracts\BaseRepositoryInterface;
use App\Models\Discount;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepositoryInterface<Discount>
 */
interface DiscountRepositoryInterface extends BaseRepositoryInterface
{
    /**
     * Descuentos por nombre. `search` filtra por nombre.
     *
     * @return LengthAwarePaginator<int, Discount>
     */
    public function paginateCatalog(ListQuery $query, ?string $search, ?bool $isActive): LengthAwarePaginator;

    /**
     * @return list<string>
     */
    public function names(): array;

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateModel(Discount $discount, array $data): Discount;

    public function updateStatus(Discount $discount, bool $isActive): Discount;
}
