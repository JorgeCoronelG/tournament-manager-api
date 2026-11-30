<?php

namespace App\Http\Requests\Auth;

/**
 * Primer paso del registro en la app: revisa los datos (correo y celular libres, contraseña, edad...) antes de
 * pedir la selfie, para que el jugador no se tome la foto y luego se entere de que su correo ya existe.
 * Mismas reglas y mensajes que el registro, sin la foto ni el cliente.
 */
class SignupCheckRequest extends SignupRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['photo'], $rules['client']);

        return $rules;
    }
}
