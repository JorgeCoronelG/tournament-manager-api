<?php

namespace App\Http\Requests\Discounts;

use App\Core\Enum\Message;
use App\Helpers\Names;
use App\Models\Discount;
use Closure;

trait ValidatesDiscountName
{
    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            $this->merge(['name' => trim($name)]);
        }
    }

    /**
     * Único en el catálogo (incluidos los inactivos), sin distinguir mayúsculas, acentos ni espacios extra.
     */
    private function uniqueDiscountName(?int $ignoreId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoreId): void {
            if (! is_string($value)) {
                return;
            }

            $names = Discount::query()
                ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->pluck('name');

            if (Names::anyMatches($names, $value)) {
                $fail(Message::DISCOUNT_NAME_TAKEN);
            }
        };
    }
}
