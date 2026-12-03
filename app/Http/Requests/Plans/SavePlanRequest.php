<?php

namespace App\Http\Requests\Plans;

use App\Data\Plans\PlanData;
use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Alta y edición de planes. Al editar, tope y precio son opcionales; `is_active` nunca se acepta aquí.
 */
class SavePlanRequest extends FormRequest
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
        $presence = $this->isMethod('POST') ? 'required' : 'sometimes';
        $current = $this->route('plan');

        return [
            'name' => ['required', 'string', 'max:'.Plan::NAME_MAX_LENGTH, $this->uniquePlanName($current instanceof Plan ? $current->id : null)],
            'max_teams' => [$presence, 'required', 'integer', 'between:'.Plan::MIN_TEAMS.','.Plan::MAX_TEAMS],
            'monthly_price' => [$presence, 'required', 'numeric', 'decimal:0,2', 'between:0,'.Plan::MAX_MONTHLY_PRICE],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nombre',
            'max_teams' => 'tope de equipos',
            'monthly_price' => 'precio mensual',
        ];
    }

    public function toData(): PlanData
    {
        return PlanData::from($this->validated());
    }
}
