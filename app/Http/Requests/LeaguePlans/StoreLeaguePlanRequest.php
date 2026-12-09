<?php

namespace App\Http\Requests\LeaguePlans;

use App\Models\LeaguePlan;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Que el plan y el descuento estén activos lo valida LeaguePlanService.
 */
class StoreLeaguePlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'quantity' => ['required', 'integer', 'between:'.LeaguePlan::MIN_QUANTITY.','.LeaguePlan::MAX_QUANTITY],
            'discount_id' => ['nullable', 'integer', 'exists:discounts,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'plan_id' => 'plan',
            'quantity' => 'cantidad',
            'discount_id' => 'descuento',
        ];
    }

    public function discountId(): ?int
    {
        return $this->filled('discount_id') ? $this->integer('discount_id') : null;
    }
}
