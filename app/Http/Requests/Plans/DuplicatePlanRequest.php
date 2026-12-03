<?php

namespace App\Http\Requests\Plans;

use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;

class DuplicatePlanRequest extends FormRequest
{
    use ValidatesPlanName;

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
            'name' => ['nullable', 'string', 'max:'.Plan::NAME_MAX_LENGTH, $this->uniquePlanName()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => 'nombre'];
    }

    public function planName(): ?string
    {
        return $this->filled('name') ? $this->string('name')->value() : null;
    }
}
