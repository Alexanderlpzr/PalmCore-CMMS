<?php

use App\Exceptions\BusinessRuleException;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\IdempotencyMiddleware;
use App\Http\Middleware\LogApiRequest;
use App\Http\Middleware\RecordUserActivity;
use App\Http\Middleware\RedirectToCanonicalDomain;
use App\Http\Middleware\ResolveApiTenant;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust Railway's load balancer so Laravel reads X-Forwarded-Proto: https
        // and generates https:// URLs for assets, redirects, and cookies.
        $middleware->trustProxies(at: '*');

        // De primero: lo que le pide cada persona al servidor incluye a los demás middleware.
        $middleware->prepend(RecordUserActivity::class);

        // www → dominio pelado. Va con append (no prepend) para correr DESPUÉS de
        // TrustProxies: así ve el X-Forwarded-Proto y arma el destino en https,
        // sin un salto extra http→https. Antes que SecurityHeaders, para no procesar
        // de más en un request que solo se va a redirigir.
        $middleware->append(RedirectToCanonicalDomain::class);

        $middleware->append(SecurityHeaders::class);

        $middleware->api(append: [
            HandleCors::class,
            LogApiRequest::class,
        ]);

        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'api.tenant' => ResolveApiTenant::class,
            'idempotency' => IdempotencyMiddleware::class,
            'super-admin' => EnsureSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // Peticiones de Livewire manipuladas a mano (escáneres de vulnerabilidades): el
        // navegador nunca escribe en una propiedad bloqueada ni manda un número como
        // notificación. Livewire y Filament ya las rechazan; registrarlas como ERROR solo
        // tapa las fallas reales en la página de errores de la plataforma.
        $exceptions->dontReport(CannotUpdateLockedPropertyException::class);

        $exceptions->dontReportWhen(
            fn (Throwable $e): bool => $e instanceof TypeError
                && str_contains($e->getMessage(), 'Filament\Notifications\Collection::'),
        );

        $exceptions->render(function (BusinessRuleException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'detail' => $e->detail,
            ], 409);
        });
    })->create();
