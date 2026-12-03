<?php

namespace App\Http\Requests\Plans;

use App\Core\Enum\Message;
use App\Helpers\Names;
use App\Models\Plan;
use Closure;

trait ValidatesPlanName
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
    private function uniquePlanName(?int $ignoreId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoreId): void {
            if (! is_string($value)) {
                return;
            }

            $names = Plan::query()
                ->when($ignoreId !== null, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->pluck('name');

            if (Names::anyMatches($names, $value)) {
                $fail(Message::PLAN_NAME_TAKEN);
            }
        };
    }
}
