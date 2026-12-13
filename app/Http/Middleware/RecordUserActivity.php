<?php

namespace App\Http\Middleware;

use App\Domain\Platform\Enums\UsagePeriod;
use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\UserActivity;
use App\Services\ImpersonationService;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cuánto le pide cada persona al servidor: cuenta sus solicitudes y el tiempo de procesador
 * que gastaron, sumado por día. No guarda qué pantalla abrió ni qué hizo.
 *
 * Es tiempo de procesador y no de espera: una pantalla que tarda dos segundos esperando a
 * la base de datos no ocupó el servidor dos segundos.
 */
class RecordUserActivity
{
    private const START = 'user_activity.cpu_start';

    private const WHO = 'user_activity.who';

    public function handle(Request $request, Closure $next): Response
    {
        // Desde public/index.php: preparar la aplicación también es trabajo de esta solicitud.
        $request->attributes->set(self::START, self::milliseconds(
            defined('FRONDA_CPU_START') ? FRONDA_CPU_START : getrusage(),
        ));

        $response = $next($request);

        // Se anota aquí quién fue y se guarda después de responder, porque para entonces
        // SyncSpatieTeamId ya soltó la empresa. `hasUser` no consulta: si nadie preguntó
        // por el usuario en toda la solicitud, es que no hizo falta saberlo.
        if (Auth::hasUser()) {
            $request->attributes->set(self::WHO, [
                // «Entrar como el dueño» es trabajo del superadministrador, no del dueño.
                $request->hasSession()
                    ? $request->session()->get(ImpersonationService::SESSION_KEY.'.impersonator_id', Auth::id())
                    : Auth::id(),
                CurrentTenant::isSet() ? CurrentTenant::id() : Filament::getTenant()?->getKey(),
            ]);
        }

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $who = $request->attributes->get(self::WHO);

        if ($who === null) {
            return;
        }

        [$userId, $tenantId] = $who;
        $spent = max(0, self::milliseconds(getrusage()) - (int) $request->attributes->get(self::START));
        $date = CarbonImmutable::now(UsagePeriod::TIMEZONE)->toDateString();

        // Una medición que falla no puede dañarle nada a nadie: la respuesta ya salió.
        rescue(fn () => UserActivity::query()->upsert(
            [[
                'id' => "{$date}|{$tenantId}|{$userId}",
                'date' => $date,
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'requests' => 1,
                'cpu_ms' => $spent,
                'last_at' => now(),
            ]],
            uniqueBy: ['id'],
            update: [
                'requests' => DB::raw('user_activities.requests + 1'),
                'cpu_ms' => DB::raw('user_activities.cpu_ms + excluded.cpu_ms'),
                'last_at',
            ],
        ), report: false);
    }

    /** @param array<string, int> $usage */
    private static function milliseconds(array $usage): int
    {
        return (int) round(
            ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000,
        );
    }
}
