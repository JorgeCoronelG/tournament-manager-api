<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * App móvil, "Mis datos" > Editar: el usuario cambia su celular (10 dígitos, único).
 * Correo, fecha de nacimiento y rama no se editan aquí: el correo es el acceso y la recuperación de la cuenta,
 * y la fecha y la rama deciden en qué torneos puede jugar (los corrige el encargado desde el panel).
 */
class UpdateProfileRequest extends FormRequest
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
        $user = $this->user();

        return [
            'phone' => [
                'required', 'string', 'digits:10',
                Rule::unique('users')->whereNull('deleted_at')->ignore($user instanceof User ? $user->id : null),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.unique' => 'Ya existe una cuenta con este teléfono.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'phone' => 'teléfono',
        ];
    }

    public function phone(): string
    {
        return $this->string('phone')->toString();
    }
}
