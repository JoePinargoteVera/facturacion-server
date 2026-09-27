<?php

use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('actualiza el perfil y exige la contraseña actual para cambiar credenciales', function (): void {
    $company = Company::factory()->create();
    $user = User::factory()->for($company)->create(['password' => 'password']);
    $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];

    $this->withHeaders($headers)->putJson('/api/auth/profile', [
        'name' => 'Nombre Actualizado',
        'email' => 'actualizado@example.test',
        'date_of_birth' => '1994-06-15',
        'phone' => '0999999999',
    ])->assertOk()->assertJsonPath('data.name', 'Nombre Actualizado')
        ->assertJsonPath('data.date_of_birth', '1994-06-15')
        ->assertJsonPath('data.phone', '0999999999');

    $this->withHeaders($headers)->putJson('/api/auth/profile', [
        'name' => 'Nombre Actualizado',
        'email' => 'actualizado@example.test',
        'date_of_birth' => now()->addDay()->toDateString(),
    ])->assertUnprocessable();

    $this->withHeaders($headers)->putJson('/api/auth/password', [
        'current_password' => 'incorrecta',
        'password' => 'nueva-segura',
        'password_confirmation' => 'nueva-segura',
    ])->assertUnprocessable();

    $refreshId = fake()->uuid();
    DB::table('refresh_tokens')->insert([
        'id' => $refreshId, 'user_id' => $user->id, 'token' => hash('sha256', 'refresh'),
        'family_id' => $refreshId, 'expires_at' => now()->addDay(), 'revoked' => false,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->withHeaders($headers)->putJson('/api/auth/password', [
        'current_password' => 'password',
        'password' => 'nueva-segura',
        'password_confirmation' => 'nueva-segura',
    ])->assertOk();

    expect(Hash::check('nueva-segura', $user->fresh()->password))->toBeTrue()
        ->and((bool) DB::table('refresh_tokens')->value('revoked'))->toBeTrue();
});

it('envia un enlace de recuperación genérico y acepta el token durante su vigencia', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email' => 'recovery@example.test']);

    $this->postJson('/api/auth/forgot-password', ['email' => $user->email])
        ->assertStatus(202)
        ->assertJsonPath('message', 'Si el correo esta registrado, recibiras un enlace valido durante 60 minutos.');
    Notification::assertSentTo($user, ResetPassword::class);

    $token = Password::broker()->createToken($user);
    $this->postJson('/api/auth/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'restablecida-segura',
        'password_confirmation' => 'restablecida-segura',
    ])->assertOk();

    expect(Hash::check('restablecida-segura', $user->fresh()->password))->toBeTrue();
});
