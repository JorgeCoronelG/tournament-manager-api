<?php

namespace App\Http\Resources\Auth;

use App\Core\Enum\Role as RoleEnum;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property User $resource
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'first_name' => $this->resource->first_name,
            'last_name' => $this->resource->last_name,
            'email' => $this->resource->email,
            'phone' => $this->resource->phone,
            'user_code' => $this->resource->user_code,
            'photo_url' => $this->resource->photo_url,
            // Día (Y-m-d) desde el que puede cambiar su foto; null si ya puede.
            'photo_change_available_at' => $this->resource->photoChangeAvailableAt()?->toDateString(),
            // Solo los jugadores tienen fecha de nacimiento (players.birth_date); el perfil de la app la muestra.
            'birth_date' => $this->resource->player?->birth_date?->toDateString(),
            // Rama del jugador (male/female): la app la usa para decir "Jugadora", "Delegada"...
            'gender' => $this->resource->player?->gender?->value,
            'roles' => $this->roles(),
        ];
    }

    /**
     * Roles del catálogo que la app conoce; ignora cualquier otro id.
     *
     * @return array<int, array{id: int, code: string, name: string}>
     */
    private function roles(): array
    {
        return $this->resource->roles
            ->map(function (Role $role): ?array {
                $known = RoleEnum::tryFrom((int) $role->id);

                return $known === null
                    ? null
                    : ['id' => (int) $known->value, 'code' => $known->code(), 'name' => $role->name];
            })
            ->filter()
            ->values()
            ->all();
    }
}
