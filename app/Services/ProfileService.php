<?php

namespace App\Services;

use App\Contracts\Services\PhotoProcessorInterface;
use App\Contracts\Services\ProfileServiceInterface;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Mi perfil" de la app móvil: el usuario edita su celular y cambia su foto.
 */
class ProfileService implements ProfileServiceInterface
{
    public function __construct(protected PhotoProcessorInterface $photoProcessor) {}

    public function updatePhone(User $user, string $phone): User
    {
        $user->phone = $phone;
        $user->save();

        return $user->refresh()->load(['roles', 'player']);
    }

    /**
     * @throws Throwable
     */
    public function updatePhoto(User $user, UploadedFile $photo): User
    {
        $disk = Storage::disk('public');
        $path = SignupService::PHOTO_DIRECTORY.'/'.Str::uuid().'.webp';
        $disk->put($path, $this->photoProcessor->process($photo));
        $oldPhoto = $user->getRawOriginal('photo_url');

        try {
            // Solo la ruta: el modelo arma la URL al leerla (ver User::photoUrl).
            $user->fill(['photo_url' => $path]);
            $user->save();
        } catch (Throwable $e) {
            $disk->delete($path);

            throw $e;
        }

        // La foto anterior (si era nuestra) ya no la usa nadie.
        if (is_string($oldPhoto) && str_starts_with($oldPhoto, SignupService::PHOTO_DIRECTORY.'/')) {
            $disk->delete($oldPhoto);
        }

        return $user->refresh()->load(['roles', 'player']);
    }
}
