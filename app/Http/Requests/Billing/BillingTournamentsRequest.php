<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class BillingTournamentsRequest extends FormRequest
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
        return ['league_id' => ['required', 'integer', 'exists:leagues,id']];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['league_id' => 'liga'];
    }
}
