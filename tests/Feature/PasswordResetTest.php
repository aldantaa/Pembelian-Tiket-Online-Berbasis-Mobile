<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(): User
    {
        return User::create([
            'name' => 'Pengguna Pengujian',
            'email' => 'reset@example.com',
            'phone' => '081234567890',
            'password' => Hash::make('PasswordLama123'),
            'role' => 'user',
        ]);
    }

    public function test_registered_email_receives_password_reset_notification(): void
    {
        Notification::fake();

        $user = $this->createUser();

        $this->post(route('password.email'), [
            'email' => $user->email,
        ])
            ->assertRedirect()
            ->assertSessionHas(
                'status',
                'Jika email terdaftar, tautan reset password akan dikirim.'
            );

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_unknown_email_receives_same_generic_response(): void
    {
        Notification::fake();

        $this->post(route('password.email'), [
            'email' => 'tidakterdaftar@example.com',
        ])
            ->assertRedirect()
            ->assertSessionHas(
                'status',
                'Jika email terdaftar, tautan reset password akan dikirim.'
            );

        Notification::assertNothingSent();
    }

    public function test_user_can_reset_password_with_valid_token(): void
    {
        $user = $this->createUser();

        $token = Password::createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'PasswordBaru123',
            'password_confirmation' => 'PasswordBaru123',
        ])
            ->assertRedirect(route('login'))
            ->assertSessionHas('success');

        $user->refresh();

        $this->assertTrue(
            Hash::check('PasswordBaru123', $user->password)
        );

        $this->assertFalse(
            Hash::check('PasswordLama123', $user->password)
        );

        $this->post('/login', [
            'login' => $user->email,
            'password' => 'PasswordBaru123',
        ])->assertRedirect('/schedules');

        $this->assertAuthenticatedAs($user);
    }

    public function test_invalid_reset_token_is_rejected(): void
    {
        $user = $this->createUser();

        $this->post(route('password.update'), [
            'token' => 'token-yang-salah',
            'email' => $user->email,
            'password' => 'PasswordBaru123',
            'password_confirmation' => 'PasswordBaru123',
        ])
            ->assertSessionHasErrors('email');

        $this->assertTrue(
            Hash::check('PasswordLama123', $user->fresh()->password)
        );
    }

    public function test_expired_reset_token_is_rejected(): void
    {
        $user = $this->createUser();

        $token = Password::createToken($user);

        $this->travel(61)->minutes();

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'PasswordBaru123',
            'password_confirmation' => 'PasswordBaru123',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(
            Hash::check('PasswordLama123', $user->fresh()->password)
        );

        $this->travelBack();
    }
}
