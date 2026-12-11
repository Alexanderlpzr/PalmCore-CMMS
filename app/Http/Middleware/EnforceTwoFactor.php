<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige el doble factor de Filament a quien tiene más poder: el superadministrador
 * siempre, y los dueños de empresa cuando la plataforma lo pide
 * (palmcore.security.require_two_factor_for_owners).
 *
 * Los paneles registran este middleware como el de «doble factor requerido» (ver
 * multiFactorAuthenticationRequiredMiddlewareName): Filament lo pone en cada página, y
 * aquí se decide por usuario, porque la exigencia del panel se evalúa al registrar las
 * rutas y no puede depender de quién entra. A quien le falta, se le manda a configurarlo
 * antes de dejarlo seguir; los demás pasan sin más.
 */
class EnforceTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User || ! $this->mustUseTwoFactor($user)) {
            return $next($request);
        }

        if (MultiFactorChallenge::make()->hasEnabledProviders($user)) {
            return $next($request);
        }

        return redirect()->guest(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
    }

    private function mustUseTwoFactor(User $user): bool
    {
        if ($user->is_super_admin) {
            return true;
        }

        if (! config('palmcore.security.require_two_factor_for_owners', false)) {
            return false;
        }

        return $user->tenants()->wherePivot('is_owner', true)->exists();
    }
}
