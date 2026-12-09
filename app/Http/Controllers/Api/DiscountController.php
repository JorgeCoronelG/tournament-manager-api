<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\DiscountServiceInterface;
use App\Core\BaseApiController;
use App\Core\Classes\ListQuery;
use App\Http\Requests\Discounts\DuplicateDiscountRequest;
use App\Http\Requests\Discounts\SaveDiscountRequest;
use App\Http\Requests\Discounts\UpdateDiscountStatusRequest;
use App\Http\Resources\Discounts\DiscountResource;
use App\Models\Discount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DiscountController extends BaseApiController
{
    public function __construct(protected DiscountServiceInterface $discountService) {}

    public function index(Request $request): JsonResponse
    {
        $discounts = $this->discountService->paginateCatalog(
            ListQuery::fromRequest($request),
            $this->parseSearch($request),
            $this->parseBool($request, 'is_active')
        );

        return $this->showAll(DiscountResource::collection($discounts));
    }

    public function store(SaveDiscountRequest $request): JsonResponse
    {
        return $this->showOne(new DiscountResource($this->discountService->createDiscount($request->toData())), Response::HTTP_CREATED);
    }

    public function show(Discount $discount): JsonResponse
    {
        return $this->showOne(new DiscountResource($discount));
    }

    public function update(SaveDiscountRequest $request, Discount $discount): JsonResponse
    {
        return $this->showOne(new DiscountResource($this->discountService->updateDiscount($discount, $request->toData())));
    }

    public function updateStatus(UpdateDiscountStatusRequest $request, Discount $discount): JsonResponse
    {
        return $this->showOne(new DiscountResource($this->discountService->changeStatus($discount, $request->boolean('is_active'))));
    }

    public function duplicate(DuplicateDiscountRequest $request, Discount $discount): JsonResponse
    {
        return $this->showOne(new DiscountResource($this->discountService->duplicate($discount, $request->discountName())), Response::HTTP_CREATED);
    }
}
