<?php

namespace App\Http\Requests\Sanctions;

class StoreSanctionRequest extends SaveSanctionRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['player_id' => ['required', 'integer']] + parent::rules();
    }

    public function playerId(): int
    {
        return $this->integer('player_id');
    }
}
