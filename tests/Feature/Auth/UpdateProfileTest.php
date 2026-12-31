<?php

namespace Tests\Feature\Auth;

use App\Contracts\Services\PhotoProcessorInterface;
use App\Core\Enum\Role as RoleEnum;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\Feature\Teams\InteractsWithTeams;
use Tests\TestCase;

/**
 * App móvil, Mi perfil: editar el celular (PATCH /user) y cambiar la selfie (POST /user/photo).
 */
class UpdateProfileTest extends TestCase
{
    use InteractsWithTeams, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->createRole(RoleEnum::PLAYER);
        $this->mock(PhotoProcessorInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('process')->andReturn('webp-bytes');
        });
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();

        return $this->authHeader($user->createToken('t')->plainTextToken) + ['Accept' => 'application/json'];
    }

    private function updatePhone(User $user, mixed $phone): TestResponse
    {
        return $this->patchJson('/api/user', ['phone' => $phone], $this->headersFor($user));
    }

    private function updatePhoto(User $user, ?UploadedFile $photo): TestResponse
    {
        return $this->post('/api/user/photo', ['photo' => $photo], $this->headersFor($user));
    }

    public function test_a_user_changes_his_phone(): void
    {
        $manager = $this->createManagerUser(['phone' => '5511112222']);

        $this->updatePhone($manager, '5533334444')
            ->assertOk()
            ->assertJsonPath('phone', '5533334444')
            ->assertJsonPath('email', $manager->email);

        $this->assertSame('5533334444', $manager->fresh()?->phone);
    }

    public function test_he_can_keep_his_own_phone(): void
    {
        $manager = $this->createManagerUser(['phone' => '5511112222']);

        $this->updatePhone($manager, '5511112222')->assertOk();
    }

    public function test_the_phone_must_have_10_digits_and_be_free(): void
    {
        $this->createManagerUser(['phone' => '5599998888']);
        $manager = $this->createManagerUser(['phone' => '5511112222']);

        $this->updatePhone($manager, '')->assertStatus(422)->assertJsonStructure(['error' => ['phone']]);
        $this->updatePhone($manager, '55123')->assertStatus(422)->assertJsonStructure(['error' => ['phone']]);
        $this->updatePhone($manager, '55-1234-567')->assertStatus(422)->assertJsonStructure(['error' => ['phone']]);
        $this->updatePhone($manager, '5599998888')
            ->assertStatus(422)
            ->assertJsonPath('error.phone.0', 'Ya existe una cuenta con este teléfono.');

        $this->assertSame('5511112222', $manager->fresh()?->phone);
    }

    public function test_a_user_changes_his_photo_and_the_old_one_is_deleted(): void
    {
        $manager = $this->createManagerUser(['photo_url' => null]);

        $this->updatePhoto($manager, UploadedFile::fake()->image('selfie.jpg', 600, 800))->assertOk();
        $first = $manager->fresh()?->getRawOriginal('photo_url');
        $this->assertIsString($first);
        $this->assertStringStartsWith('users/photos/', $first);
        Storage::disk('public')->assertExists($first);

        $this->updatePhoto($manager, UploadedFile::fake()->image('otra.jpg', 600, 800))
            ->assertOk()
            ->assertJsonStructure(['photo_url']);
        $second = $manager->fresh()?->getRawOriginal('photo_url');

        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        $this->assertSame([$second], Storage::disk('public')->files('users/photos'));
    }

    public function test_the_photo_can_be_changed_once_every_30_days(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 28)->setTime(22, 0));
        $manager = $this->createManagerUser(['photo_url' => null]);
        $photo = fn () => UploadedFile::fake()->image('selfie.jpg', 600, 800);

        // La primera foto no cuenta como cambio.
        $this->updatePhoto($manager, $photo())->assertOk()->assertJsonPath('photo_change_available_at', null);
        $this->updatePhoto($manager, $photo())->assertOk()->assertJsonPath('photo_change_available_at', '2027-01-27');
        $kept = $manager->fresh()?->getRawOriginal('photo_url');

        $this->travelTo(now()->setDate(2027, 1, 26)->setTime(23, 59));
        $this->updatePhoto($manager->refresh(), $photo())
            ->assertStatus(422)
            ->assertJsonPath('error.photo.0', 'Podrás cambiar tu foto a partir del 27 de enero.');
        $this->assertSame($kept, $manager->fresh()?->getRawOriginal('photo_url'));

        // Desde ese día, a cualquier hora.
        $this->travelTo(now()->setDate(2027, 1, 27)->setTime(0, 0));
        $this->updatePhoto($manager->refresh(), $photo())->assertOk()->assertJsonPath('photo_change_available_at', '2027-02-26');
    }

    public function test_the_photo_is_required_and_must_be_an_image_big_enough(): void
    {
        $manager = $this->createManagerUser();

        $this->updatePhoto($manager, null)->assertStatus(422)->assertJsonStructure(['error' => ['photo']]);
        $this->updatePhoto($manager, UploadedFile::fake()->image('chica.jpg', 100, 100))
            ->assertStatus(422)->assertJsonStructure(['error' => ['photo']]);
        $this->updatePhoto($manager, UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'))
            ->assertStatus(422)->assertJsonStructure(['error' => ['photo']]);

        $this->assertSame([], Storage::disk('public')->files('users/photos'));
    }

    public function test_it_needs_a_session(): void
    {
        $this->patchJson('/api/user', ['phone' => '5533334444'])->assertUnauthorized();
        $this->postJson('/api/user/photo')->assertUnauthorized();
    }
}
