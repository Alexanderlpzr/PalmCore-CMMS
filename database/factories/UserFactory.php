<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'is_active' => true,
            'is_super_admin' => false,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function withTwoFactor(): static
    {
        return $this->state([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => encrypt(json_encode([
                'recovery-code-one', 'recovery-code-two', 'recovery-code-three',
            ])),
            'two_factor_confirmed_at' => now(),
        ]);
    }

    /**
     * El superadministrador no puede usar los paneles sin doble factor (EnforceTwoFactor):
     * el que crean las pruebas ya lo trae configurado, como lo tendrá el real. Para probar
     * la exigencia, withoutAppAuthentication() lo deja sin configurar.
     */
    public function configure(): static
    {
        return $this->afterMaking(function (User $user): void {
            if ($user->is_super_admin && ! array_key_exists('app_authentication_secret', $user->getAttributes())) {
                $user->app_authentication_secret = 'JBSWY3DPEHPK3PXP';
            }
        });
    }

    public function withAppAuthentication(): static
    {
        return $this->state(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP']);
    }

    public function withoutAppAuthentication(): static
    {
        return $this->state(['app_authentication_secret' => null]);
    }
}
