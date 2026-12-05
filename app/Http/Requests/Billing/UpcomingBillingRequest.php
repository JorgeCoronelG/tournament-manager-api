<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class UpcomingBillingRequest extends FormRequest
{
    use ValidatesBillingFilters;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->filterRules();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['league_id' => 'liga', 'tournament_id' => 'torneo'];
    }
}
