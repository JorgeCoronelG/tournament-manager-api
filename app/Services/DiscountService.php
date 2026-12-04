<?php

namespace App\Services;

use App\Contracts\Repositories\DiscountRepositoryInterface;
use App\Contracts\Services\DiscountServiceInterface;
use App\Core\BaseService;
use App\Core\Classes\ListQuery;
use App\Core\Enum\DiscountDuration;
use App\Core\Enum\Message;
use App\Data\Discounts\DiscountData;
use App\Exceptions\CustomErrorException;
use App\Helpers\Names;
use App\Models\Discount;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\Response;

/**
 * @extends BaseService<Discount>
 */
class DiscountService extends BaseService implements DiscountServiceInterface
{
    public function __construct(protected DiscountRepositoryInterface $discountRepository)
    {
        parent::__construct($discountRepository);
    }

    public function paginateCatalog(ListQuery $query, ?string $search, ?bool $isActive): LengthAwarePaginator
    {
        return $this->discountRepository->paginateCatalog($query, $search, $isActive);
    }

    public function createDiscount(DiscountData $data): Discount
    {
        return $this->discountRepository->create($data->toArray());
    }

    public function updateDiscount(Discount $discount, DiscountData $data): Discount
    {
        $percentage = $data->percentage ?? $discount->percentage;
        $type = $data->duration_type ?? $discount->duration_type;
        $months = $type === DiscountDuration::MONTHS ? ($data->duration_months ?? $discount->duration_months) : null;

        $changesTerms = round($percentage, 2) !== round($discount->percentage, 2)
            || $type !== $discount->duration_type
            || $months !== $discount->duration_months;

        if ($changesTerms && $discount->isInUse()) {
            throw new CustomErrorException(Message::DISCOUNT_IN_USE_LOCKED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->discountRepository->updateModel($discount, [
            'name' => $data->name,
            'percentage' => $percentage,
            'duration_type' => $type,
            'duration_months' => $months,
        ]);
    }

    public function changeStatus(Discount $discount, bool $isActive): Discount
    {
        return $this->discountRepository->updateStatus($discount, $isActive);
    }

    public function duplicate(Discount $discount, ?string $name): Discount
    {
        return $this->discountRepository->create([
            'name' => $name ?? $this->copyName($discount->name),
            'percentage' => $discount->percentage,
            'duration_type' => $discount->duration_type,
            'duration_months' => $discount->duration_months,
        ]);
    }

    /**
     * Primer «(copia)», «(copia 2)»... libre; el nombre original se recorta si no cabe con el sufijo.
     */
    private function copyName(string $original): string
    {
        $existing = $this->discountRepository->names();
        $number = 1;

        do {
            $suffix = $number === 1 ? ' (copia)' : " (copia {$number})";
            $name = rtrim(mb_substr($original, 0, Discount::NAME_MAX_LENGTH - mb_strlen($suffix))).$suffix;
            $number++;
        } while (Names::anyMatches($existing, $name));

        return $name;
    }
}
