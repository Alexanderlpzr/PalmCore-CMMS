<?php

use App\Domain\Platform\Services\PlatformUserService;
use App\Filament\Pages\Auth\Login;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * PR-5 — 2FA Enforcement: UserFactory state and TwoFactorAuthenticatable trait.
 */
it('withTwoFactor factory state produces a confirmed 2FA user', function () {
    $user = User::factory()->withTwoFactor()->create();

    expect($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->two_factor_secret)->not->toBeNull()
        ->and($user->two_factor_recovery_codes)->not->toBeNull();
});

it('hasEnabledTwoFactorAuthentication returns true for withTwoFactor user', function () {
    $user = User::factory()->withTwoFactor()->create();

    expect($user->hasEnabledTwoFactorAuthentication())->toBeTrue();
});

it('hasEnabledTwoFactorAuthentication returns false for standard user', function () {
    $user = User::factory()->create();

    expect($user->hasEnabledTwoFactorAuthentication())->toBeFalse();
});

it('two_factor_secret is stored encrypted and differs from plaintext', function () {
    $user = User::factory()->withTwoFactor()->create();

    $raw = User::find($user->id)->getAttributes()['two_factor_secret'];

    expect($raw)->not->toBe('JBSWY3DPEHPK3PXP');
});

it('two_factor_confirmed_at is cast to a Carbon date', function () {
    $user = User::factory()->withTwoFactor()->create();

    expect($user->two_factor_confirmed_at)->toBeInstanceOf(CarbonInterface::class);
});

it('standard factory creates user with null two_factor columns', function () {
    $user = User::factory()->create();

    expect($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull();
});

// ── Doble factor de los paneles (Filament) ──────────────────────────────────
// Hasta 2026-12-10 el doble factor de Fortify nunca se pedía al entrar por /admin/login
// ni /platform/login, y al superadministrador solo se le mostraba un aviso.

function codigoDeLaApp(User $user): string
{
    return AppAuthentication::make()->getCurrentCode($user);
}

it('sends a super admin without two-factor to set it up before anything else', function (string $panel): void {
    $superAdmin = User::factory()->withoutAppAuthentication()->create(['is_super_admin' => true]);
    $path = $panel === 'admin'
        ? '/admin/'.Tenant::factory()->create()->slug
        : '/platform/platform-dashboard';

    Filament::setCurrentPanel(Filament::getPanel($panel));

    $this->actingAs($superAdmin->fresh())
        ->get($path)
        ->assertRedirect(Filament::getPanel($panel)->getSetUpRequiredMultiFactorAuthenticationUrl());
})->with([
    'plataforma' => ['platform'],
    'empresas' => ['admin'],
]);

it('lets a super admin with two-factor in', function (): void {
    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    expect($superAdmin->getAppAuthenticationSecret())->not->toBeNull();

    $this->actingAs($superAdmin->fresh())
        ->get('/platform/platform-dashboard')
        ->assertOk();
});

it('does not force two-factor on company users', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create(['is_super_admin' => false]);
    $user->tenants()->attach($tenant->id, ['joined_at' => now()]);

    $response = $this->actingAs($user->fresh())->get('/admin/'.$tenant->slug);

    expect($response->headers->get('Location'))
        ->not->toBe(Filament::getPanel('admin')->getSetUpRequiredMultiFactorAuthenticationUrl());
});

it('asks for the app code on the panel login and only then signs in', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('platform'));
    $superAdmin = User::factory()->create(['is_super_admin' => true, 'password' => bcrypt('password')]);

    $login = Livewire::test(Login::class)
        ->fillForm(['email' => $superAdmin->email, 'password' => 'password'])
        ->call('authenticate');

    $this->assertGuest();

    $login->set('data.multiFactor.app.code', '000000')
        ->call('authenticate')
        ->assertHasErrors();

    $this->assertGuest();

    $login->set('data.multiFactor.app.code', codigoDeLaApp($superAdmin))
        ->call('authenticate')
        ->assertRedirect();

    $this->assertAuthenticatedAs($superAdmin);
});

it('stores the app secret encrypted and hidden', function (): void {
    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    $raw = DB::table('users')->where('id', $superAdmin->id)->value('app_authentication_secret');

    expect($raw)->not->toBe('JBSWY3DPEHPK3PXP')
        ->and($superAdmin->toArray())->not->toHaveKey('app_authentication_secret');
});

it('clears the panel two-factor too when the platform resets it', function (): void {
    $actor = User::factory()->create(['is_super_admin' => true]);
    $tenant = Tenant::factory()->create();
    $user = User::factory()->withAppAuthentication()->create();
    $user->tenants()->attach($tenant->id, ['joined_at' => now()]);
    $user->saveAppAuthenticationRecoveryCodes(['uno', 'dos']);

    app(PlatformUserService::class)->resetTwoFactor($user, $actor);

    expect($user->refresh()->getAppAuthenticationSecret())->toBeNull()
        ->and($user->getAppAuthenticationRecoveryCodes())->toBeNull();
});
