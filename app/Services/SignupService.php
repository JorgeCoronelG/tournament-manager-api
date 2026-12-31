<?php

namespace App\Services;

use App\Contracts\Repositories\AuthRepositoryInterface;
use App\Contracts\Services\BlockedIdentityServiceInterface;
use App\Contracts\Services\PhotoProcessorInterface;
use App\Contracts\Services\SignupServiceInterface;
use App\Contracts\Services\UserServiceInterface;
use App\Core\Enum\LoginClient;
use App\Core\Enum\Message;
use App\Core\Enum\Role as RoleEnum;
use App\Data\Auth\BecomePlayerData;
use App\Data\Auth\SignupData;
use App\Exceptions\CustomErrorException;
use App\Models\Player;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Registro propio de jugadores desde la app móvil. Siempre crea el rol jugador: delegados y árbitros
 * los da de alta el encargado de liga desde el panel.
 */
class SignupService implements SignupServiceInterface
{
    public const PHOTO_DIRECTORY = 'users/photos';

    private const QR_CODE_LENGTH = 32;

    public function __construct(
        protected UserServiceInterface $userService,
        protected AuthRepositoryInterface $authRepository,
        protected PhotoProcessorInterface $photoProcessor,
        protected BlockedIdentityServiceInterface $blockedIdentityService,
    ) {}

    public function assertCanRegister(string $email): void
    {
        $this->blockedIdentityService->assertAllowed($email);
    }

    /**
     * @return array{user: User, token: string}
     *
     * @throws Throwable
     */
    public function register(SignupData $data): array
    {
        $this->assertCanRegister($data->email);

        // La foto se procesa y guarda antes de la transacción; si algo falla después, se borra.
        $disk = Storage::disk('public');
        $path = self::PHOTO_DIRECTORY.'/'.Str::uuid().'.webp';
        $disk->put($path, $this->photoProcessor->process($data->photo));

        try {
            $user = DB::transaction(function () use ($data, $path): User {
                $user = new User;
                $user->fill([
                    'first_name' => $data->first_name,
                    'last_name' => $data->last_name,
                    'email' => $data->email,
                    'phone' => $data->phone,
                    'user_code' => $this->userService->generateUserCode(),
                    'password' => Hash::make($data->password),
                    // Solo la ruta: el modelo arma la URL al leerla (ver User::photoUrl).
                    'photo_url' => $path,
                    'is_active' => true,
                ]);
                // Él mismo eligió su contraseña: la cuenta no queda pendiente de invitación.
                $user->email_verified_at = now();
                $user->save();

                $user->roles()->attach(RoleEnum::PLAYER->value);

                $player = new Player([
                    'birth_date' => $data->birth_date,
                    'gender' => $data->gender,
                ]);
                $player->forceFill(['user_id' => $user->id, 'qr_code' => $this->generateQrCode()]);
                $player->save();

                return $user;
            });
        } catch (Throwable $e) {
            $disk->delete($path);

            throw $e;
        }

        $user->load('roles');
        $token = $this->authRepository->createToken($user, LoginClient::MOBILE->value);

        return ['user' => $user, 'token' => $token];
    }

    /**
     * @throws Throwable
     */
    public function becomePlayer(User $user, BecomePlayerData $data): User
    {
        if (Player::query()->withTrashed()->where('user_id', $user->id)->exists()) {
            throw new CustomErrorException(Message::PLAYER_PROFILE_EXISTS, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $disk = Storage::disk('public');
        $path = self::PHOTO_DIRECTORY.'/'.Str::uuid().'.webp';
        $disk->put($path, $this->photoProcessor->process($data->photo));
        $oldPhoto = $user->getRawOriginal('photo_url');

        try {
            DB::transaction(function () use ($user, $data, $path, $oldPhoto): void {
                if ($data->phone !== null) {
                    $user->phone = $data->phone;
                }
                $user->fill(['photo_url' => $path]);
                // Siempre se permite, porque pide una selfie; si ya tenía foto, cuenta como cambio.
                if (is_string($oldPhoto) && $oldPhoto !== '') {
                    $user->photo_changed_at = now();
                }
                $user->save();

                $user->roles()->syncWithoutDetaching([RoleEnum::PLAYER->value]);

                $player = new Player([
                    'birth_date' => $data->birth_date,
                    'gender' => $data->gender,
                ]);
                $player->forceFill(['user_id' => $user->id, 'qr_code' => $this->generateQrCode()]);
                $player->save();
            });
        } catch (Throwable $e) {
            $disk->delete($path);

            throw $e;
        }

        // La foto anterior (si era nuestra) ya no la usa nadie.
        if (is_string($oldPhoto) && str_starts_with($oldPhoto, self::PHOTO_DIRECTORY.'/')) {
            $disk->delete($oldPhoto);
        }

        return $user->refresh()->load(['roles', 'player']);
    }

    /**
     * El QR es fijo y nunca se muestra fuera de la app del jugador y la del árbitro.
     */
    private function generateQrCode(): string
    {
        do {
            $code = Str::random(self::QR_CODE_LENGTH);
        } while (Player::query()->withTrashed()->where('qr_code', $code)->exists());

        return $code;
    }
}
