<?php

namespace App\Http\Requests\LeaguePlans;

use App\Models\LeaguePlan;
use Illuminate\Foundation\Http\FormRequest;

/**
 * De un plan de la liga cambian la cantidad y el descuento, ambos opcionales; `discount_id: null` lo quita.
 */
class UpdateLeaguePlanRequest extends FormRequest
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
            'quantity' => ['sometimes', 'required', 'integer', 'between:'.LeaguePlan::MIN_QUANTITY.','.LeaguePlan::MAX_QUANTITY],
            'discount_id' => ['nullable', 'integer', 'exists:discounts,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'quantity' => 'cantidad',
            'discount_id' => 'descuento',
        ];
    }

    public function quantity(): ?int
    {
        return $this->has('quantity') ? $this->integer('quantity') : null;
    }

    public function discountId(): ?int
    {
        return $this->filled('discount_id') ? $this->integer('discount_id') : null;
    }
}
