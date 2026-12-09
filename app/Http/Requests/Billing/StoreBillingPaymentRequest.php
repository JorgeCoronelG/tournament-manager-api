<?php

namespace App\Http\Requests\Billing;

use App\Core\Enum\PaymentMethod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBillingPaymentRequest extends FormRequest
{
    public const MAX_PERIODS = 50;

    public const NOTE_MAX = 500;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('note'))) {
            $note = trim($this->input('note'));
            $this->merge(['note' => $note === '' ? null : $note]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'period_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_PERIODS],
            // La existencia se revisa con las filas bloqueadas, para reportarla junto con las que no están pendientes.
            'period_ids.*' => ['required', 'integer', 'distinct'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'note' => ['nullable', 'string', 'max:'.self::NOTE_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['period_ids' => 'periodos', 'period_ids.*' => 'periodo', 'paid_on' => 'fecha de pago', 'method' => 'método de pago', 'note' => 'nota'];
    }

    /**
     * @return list<int>
     */
    public function periodIds(): array
    {
        return array_values(array_map(fn ($id): int => is_numeric($id) ? (int) $id : 0, (array) $this->validated('period_ids')));
    }

    public function paidOn(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('paid_on')->value());
    }

    public function paymentMethod(): PaymentMethod
    {
        return PaymentMethod::from($this->string('method')->value());
    }

    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->value() : null;
    }
}
