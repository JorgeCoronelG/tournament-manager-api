<?php

namespace App\Http\Requests\LeaguePlans;

use App\Models\LeaguePlan;
use Illuminate\Foundation\Http\FormRequest;

/**
 * De un plan de la liga solo cambia la cantidad.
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
            'quantity' => ['required', 'integer', 'between:'.LeaguePlan::MIN_QUANTITY.','.LeaguePlan::MAX_QUANTITY],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['quantity' => 'cantidad'];
    }
}
