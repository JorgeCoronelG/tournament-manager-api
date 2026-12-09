<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class AdjustBillingPeriodRequest extends FormRequest
{
    public const REASON_MIN = 5;

    public const REASON_MAX = 500;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // 0 cobra el precio de lista; 100 deja el periodo sin cobro.
            'percentage' => ['required', 'numeric', 'between:0,100', 'decimal:0,2'],
            'reason' => ['required', 'string', 'min:'.self::REASON_MIN, 'max:'.self::REASON_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['percentage' => 'porcentaje', 'reason' => 'motivo'];
    }

    public function percentage(): float
    {
        return $this->float('percentage');
    }

    public function reason(): string
    {
        return $this->string('reason')->trim()->value();
    }
}
