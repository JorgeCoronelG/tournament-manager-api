<?php

namespace App\Http\Requests\Tournaments;

use App\Core\Enum\TournamentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTournamentStatusRequest extends FormRequest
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
        return [
            'status' => ['required', Rule::enum(TournamentStatus::class)],
        ] + ($this->activates() ? ['league_plan_id' => ['nullable', 'integer']] : []);
    }

    /**
     * Plan elegido para activar; en los demás cambios de estado se ignora. Que sea obligatorio lo valida el servicio.
     */
    public function leaguePlanId(): ?int
    {
        return $this->activates() && $this->filled('league_plan_id') ? $this->integer('league_plan_id') : null;
    }

    private function activates(): bool
    {
        return $this->input('status') === TournamentStatus::IN_PROGRESS->value;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'status' => 'estado',
            'league_plan_id' => 'plan',
        ];
    }
}
