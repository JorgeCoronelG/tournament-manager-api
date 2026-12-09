<?php

namespace App\Http\Requests\Billing;

use App\Core\Enum\BillingSort;
use App\Core\Enum\PaymentStatus;
use App\Core\Enum\QueryParam;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MonthlyBillingRequest extends FormRequest
{
    use ValidatesBillingFilters;

    /** Filtro calculado: pendientes con la gracia vencida. */
    private const OVERDUE = 'overdue';

    private const PAGE_SIZES = [5, 10, 25];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->filterRules() + [
            'month' => ['required', 'date_format:Y-m'],
            'status' => ['nullable', Rule::in([...array_column(PaymentStatus::cases(), 'value'), self::OVERDUE])],
            'sort' => ['nullable', Rule::enum(BillingSort::class)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', Rule::in(self::PAGE_SIZES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['month' => 'mes', 'league_id' => 'liga', 'tournament_id' => 'torneo', 'status' => 'estado de pago', 'sort' => 'orden', 'direction' => 'dirección', 'page' => 'página', 'per_page' => 'registros por página'];
    }

    public function month(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('month')->value().'-01');
    }

    public function paymentStatus(): ?PaymentStatus
    {
        if ($this->overdueOnly()) {
            return PaymentStatus::PENDING;
        }

        return $this->filled('status') ? PaymentStatus::from($this->string('status')->value()) : null;
    }

    public function overdueOnly(): bool
    {
        return $this->string('status')->value() === self::OVERDUE;
    }

    public function sort(): ?BillingSort
    {
        return $this->filled('sort') ? BillingSort::from($this->string('sort')->value()) : null;
    }

    /**
     * @return 'asc'|'desc'
     */
    public function direction(): string
    {
        return $this->string('direction')->value() === 'desc' ? 'desc' : 'asc';
    }

    public function perPage(): int
    {
        return $this->integer('per_page', QueryParam::PAGINATION_ITEMS_DEFAULT);
    }
}
