<?php

namespace App\Contracts\Services;

use App\Exceptions\CustomErrorException;
use App\Models\User;

interface AccountDeletionServiceInterface
{
    /**
     * Panel: qué pasaría al eliminar la cuenta, sin cambiar nada.
     *
     * @return array<string, mixed>
     *
     * @throws CustomErrorException 403 si es superadmin
     */
    public function preview(int $userId): array;

    /**
     * Panel: el superadmin elimina la cuenta de cualquier usuario que no sea superadmin.
     *
     * @throws CustomErrorException 403 si es superadmin; 422 con las ligas si todavía administra alguna
     */
    public function deleteByAdmin(int $userId): void;

    /**
     * App móvil: el jugador, delegado o árbitro elimina su propia cuenta con su contraseña.
     *
     * @throws CustomErrorException 403 si es superadmin o administrador de liga; 422 si la contraseña no coincide
     */
    public function deleteOwn(User $user, string $password): void;
}
