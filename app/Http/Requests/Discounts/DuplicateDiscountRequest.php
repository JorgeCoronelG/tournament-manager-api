<?php

namespace App\Http\Requests\Discounts;

use App\Models\Discount;
use Illuminate\Foundation\Http\FormRequest;

class DuplicateDiscountRequest extends FormRequest
{
    use ValidatesDiscountName;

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
            'name' => ['nullable', 'string', 'max:'.Discount::NAME_MAX_LENGTH, $this->uniqueDiscountName()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => 'nombre'];
    }

    public function discountName(): ?string
    {
        return $this->filled('name') ? $this->string('name')->value() : null;
    }
}
