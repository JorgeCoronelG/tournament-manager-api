<?php

namespace App\Http\Requests\Sanctions;

use App\Core\Enum\SanctionDuration;
use App\Data\Sanctions\SanctionData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Editar una sanción. Sancionar agrega el jugador (StoreSanctionRequest).
 */
class SaveSanctionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');

        if (is_string($reason)) {
            $this->merge(['reason' => trim($reason)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'duration_type' => ['required', Rule::enum(SanctionDuration::class)],
            'matches' => ['nullable', 'required_if:duration_type,'.SanctionDuration::MATCHES->value, 'integer', 'between:1,99'],
            'months' => ['nullable', 'required_if:duration_type,'.SanctionDuration::MONTHS->value, 'integer', 'between:1,99'],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'matches.required_if' => 'Indica cuántos partidos.',
            'months.required_if' => 'Indica cuántos meses.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'player_id' => 'jugador',
            'duration_type' => 'tipo de suspensión',
            'matches' => 'partidos',
            'months' => 'meses',
            'reason' => 'motivo',
        ];
    }

    public function toData(): SanctionData
    {
        return SanctionData::from($this->safe()->only(['duration_type', 'matches', 'months', 'reason']));
    }
}
