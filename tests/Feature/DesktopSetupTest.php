<?php

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;

uses(RefreshDatabase::class);

it('collects the company and admin account once during desktop first setup', function (): void {
    app()->detectEnvironment(fn (): string => 'desktop');
    $this->withoutMiddleware(ThrottleRequests::class);

    $this->getJson('/api/auth/desktop/setup-status')
        ->assertOk()
        ->assertJsonPath('setup_required', true);

    $this->postJson('/api/auth/register', [
        'name' => 'Administradora local',
        'email' => 'admin@desktop.example.test',
        'password' => 'password-seguro',
        'company_name' => 'Empresa local',
        'company_ruc' => '1799999999033',
    ])->assertCreated()
        ->assertJsonPath('user.is_admin', true);

    $this->getJson('/api/auth/desktop/setup-status')
        ->assertOk()
        ->assertJsonPath('setup_required', false);

    $this->postJson('/api/auth/register', [
        'name' => 'Segundo usuario',
        'email' => 'second@desktop.example.test',
        'password' => 'password-seguro',
        'company_name' => 'Otra empresa',
        'company_ruc' => '1799999999034',
    ])->assertConflict();

    expect(User::withoutGlobalScopes()->count())->toBe(1)
        ->and(Company::withoutGlobalScopes()->count())->toBe(1);
});

it('keeps the desktop setup status endpoint unavailable to web deployments', function (): void {
    app()->detectEnvironment(fn (): string => 'testing');

    $this->getJson('/api/auth/desktop/setup-status')->assertNotFound();
});

it('disables customer portal APIs in the desktop runtime', function (): void {
    app()->detectEnvironment(fn (): string => 'desktop');

    $this->postJson('/api/portal/login', [
        'identification' => '1712345678',
        'email' => 'customer@example.test',
        'password' => 'password-seguro',
    ])->assertNotFound();

    $this->postJson('/api/portal/register', [
        'identification' => '1712345678',
        'email' => 'customer@example.test',
        'password' => 'password-seguro',
        'password_confirmation' => 'password-seguro',
    ])->assertNotFound();
});

it('keeps portal APIs available to web deployments', function (): void {
    app()->detectEnvironment(fn (): string => 'testing');

    $this->postJson('/api/portal/login', [])->assertUnprocessable();
});
