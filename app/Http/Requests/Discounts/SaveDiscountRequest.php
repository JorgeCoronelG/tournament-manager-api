<?php

namespace App\Http\Requests\Discounts;

use App\Core\Enum\DiscountDuration;
use App\Core\Enum\Message;
use App\Data\Discounts\DiscountData;
use App\Models\Discount;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Alta y edición de descuentos. Al editar, porcentaje y duración son opcionales; `is_active` nunca se acepta aquí.
 */
class SaveDiscountRequest extends FormRequest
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
        $presence = $this->isMethod('POST') ? 'required' : 'sometimes';
        $current = $this->current();

        return [
            'name' => ['required', 'string', 'max:'.Discount::NAME_MAX_LENGTH, $this->uniqueDiscountName($current?->id)],
            'percentage' => [$presence, 'required', 'numeric', 'decimal:0,2', 'between:'.Discount::MIN_PERCENTAGE.','.Discount::MAX_PERCENTAGE],
            'duration_type' => [$presence, 'required', Rule::enum(DiscountDuration::class)],
            'duration_months' => $this->durationMonthsRules($current),
        ];
    }

    /**
     * Depende de la duración que quedará: la enviada o, al editar, la guardada.
     *
     * @return list<mixed>
     */
    private function durationMonthsRules(?Discount $current): array
    {
        $type = $this->has('duration_type')
            ? DiscountDuration::tryFrom((string) $this->string('duration_type'))
            : $current?->duration_type;

        if ($type === DiscountDuration::WHOLE_TOURNAMENT) {
            return ['nullable', fn (string $attribute, mixed $value, Closure $fail) => $fail(Message::DISCOUNT_MONTHS_NOT_ALLOWED)];
        }

        if ($type !== DiscountDuration::MONTHS) {
            return ['nullable'];
        }

        // Los meses guardados se conservan si no se envían.
        $presence = $current?->duration_months === null ? 'present' : 'sometimes';

        return [$presence, 'required', 'integer', 'between:'.Discount::MIN_MONTHS.','.Discount::MAX_MONTHS];
    }

    private function current(): ?Discount
    {
        $discount = $this->route('discount');

        return $discount instanceof Discount ? $discount : null;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nombre',
            'percentage' => 'porcentaje',
            'duration_type' => 'duración',
            'duration_months' => 'meses de duración',
        ];
    }

    public function toData(): DiscountData
    {
        return DiscountData::from($this->validated());
    }
}
