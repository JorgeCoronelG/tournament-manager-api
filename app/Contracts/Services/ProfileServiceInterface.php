<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;

interface ProfileServiceInterface
{
    /**
     * Cambia el celular del usuario (ya validado: 10 dígitos y sin otra cuenta con él).
     */
    public function updatePhone(User $user, string $phone): User;

    /**
     * Guarda la selfie nueva (procesada a webp) y borra la anterior si era nuestra.
     */
    public function updatePhoto(User $user, UploadedFile $photo): User;
}
