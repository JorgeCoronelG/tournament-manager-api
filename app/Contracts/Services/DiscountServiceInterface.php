<?php

namespace App\Contracts\Services;

use App\Core\Classes\ListQuery;
use App\Core\Contracts\BaseServiceInterface;
use App\Data\Discounts\DiscountData;
use App\Exceptions\CustomErrorException;
use App\Models\Discount;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseServiceInterface<Discount>
 */
interface DiscountServiceInterface extends BaseServiceInterface
{
    /**
     * @return LengthAwarePaginator<int, Discount>
     */
    public function paginateCatalog(ListQuery $query, ?string $search, ?bool $isActive): LengthAwarePaginator;

    /**
     * El descuento nace activo. Requiere nombre, porcentaje y duración.
     */
    public function createDiscount(DiscountData $data): Discount;

    /**
     * Con el descuento en uso solo cambia el nombre; lo omitido conserva su valor.
     *
     * @throws CustomErrorException
     */
    public function updateDiscount(Discount $discount, DiscountData $data): Discount;

    public function changeStatus(Discount $discount, bool $isActive): Discount;

    /**
     * Descuento nuevo y activo con las mismas condiciones; sin `$name` se llama «<nombre> (copia)», numerado si ya
     * existe.
     */
    public function duplicate(Discount $discount, ?string $name): Discount;
}
