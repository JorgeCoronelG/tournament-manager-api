<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SignupCheckTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function check(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/register/check', array_merge([
            'first_name' => 'Lucía',
            'last_name' => 'Martínez',
            'email' => 'lucia@test.com',
            'phone' => '5512345678',
            'password' => 'secreta123',
            'password_confirmation' => 'secreta123',
            'birth_date' => '2000-05-10',
            'gender' => 'female',
        ], $overrides));
    }

    public function test_accepts_valid_data_without_a_photo_and_creates_nothing(): void
    {
        $this->check()->assertNoContent();

        $this->assertDatabaseMissing('users', ['email' => 'lucia@test.com']);
    }

    public function test_rejects_an_email_or_phone_already_in_use(): void
    {
        User::factory()->create(['email' => 'lucia@test.com']);
        User::factory()->create(['phone' => '5599999999']);

        $this->check()->assertUnprocessable()->assertJsonValidationErrors(['email'], 'error');
        $this->check(['email' => 'otra@test.com', 'phone' => '5599999999'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone'], 'error');
    }

    public function test_rejects_a_short_or_unconfirmed_password(): void
    {
        $this->check(['password' => 'corta', 'password_confirmation' => 'corta'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password'], 'error');
        $this->check(['password_confirmation' => 'otra12345'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password'], 'error');
    }
}
