<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\ProfileServiceInterface;
use App\Core\BaseApiController;
use App\Http\Requests\Auth\UpdatePhotoRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Resources\Auth\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * App móvil, "Mi perfil": cualquier usuario con sesión edita su celular y cambia su foto.
 * Ambos responden como GET /user.
 */
class ProfileController extends BaseApiController
{
    public function __construct(protected ProfileServiceInterface $profileService) {}

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->showOne(new UserResource($this->profileService->updatePhone($user, $request->phone())));
    }

    public function updatePhoto(UpdatePhotoRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->showOne(new UserResource($this->profileService->updatePhoto($user, $request->photo())));
    }
}
