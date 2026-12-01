<?php

namespace App\Filament\Pages;

use App\Domain\Home\Services\HomePageService;
use App\Filament\Resources\Commercial\SalesDispatch\SalesDispatchResource;
use App\Models\Equipment;
use App\Models\Role;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Tenant entry portal — a corporate landing page (carousel, notices, news,
 * quick actions, recent activity), deliberately separate from the analytics
 * Dashboard. All data is sourced from HomePageService so this page stays thin.
 */
class Inicio extends Page
{
    /**
     * Roles that consume the analytics Dashboard daily and should land there
     * after login instead of on the corporate portal. They can still open Inicio
     * from the navigation — only the initial post-login landing is redirected.
     *
     * The maintenance engineer now runs the tenant as administrador-general, so
     * that role inherits the landing that ingeniero-mantenimiento and supervisor
     * used to have.
     */
    private const DASHBOARD_LANDING_ROLES = ['administrador-general', 'mantenimiento'];

    /** Session flag so the landing redirect fires once per session, not on every visit to Inicio. */
    private const LANDING_REDIRECT_KEY = 'landing_redirect_done';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?string $navigationLabel = 'Inicio';

    protected static ?string $title = 'Inicio';

    protected static ?int $navigationSort = -100;

    /**
     * Inicio owns the panel root (`/admin/{tenant}`), so it is where users land
     * after login and tenant resolution — the analytics Dashboard is relocated
     * to `/dashboard` (see App\Filament\Pages\Dashboard).
     */
    protected static string $routePath = '/';

    protected string $view = 'filament.pages.inicio';

    /** En el menú solo para mantenimiento: a los demás se les redirige, ver mount(). */
    public static function shouldRegisterNavigation(): bool
    {
        return self::isForMaintenance();
    }

    private static function isForMaintenance(): bool
    {
        return auth()->user()?->can('viewAny', Equipment::class) ?? false;
    }

    public static function getRoutePath(Panel $panel): string
    {
        return static::$routePath;
    }

    /**
     * Role-based landing: the first time a Dashboard-oriented role (maintenance
     * engineer / supervisor) reaches the portal root after logging in, bounce
     * them to the analytics Dashboard — that is where their day starts. A
     * one-shot session flag means later, deliberate visits to Inicio are honored.
     */
    public function mount(): void
    {
        $user = auth()->user();

        // El vigilante abre directo en la puerta: es lo único que hace en el día.
        if ($user !== null && ! self::isForMaintenance() && Porteria::canAccess()) {
            $this->redirect(Porteria::getUrl());

            return;
        }

        // Quien no trabaja en mantenimiento —la cuenta de talento humano— no tiene nada
        // que hacer aquí: el portal abre con lo que requiere atención en la planta, que
        // son equipos y órdenes. Se le lleva a su tablero siempre, no solo al entrar,
        // porque Inicio es la raíz del panel y a ella vuelve cada vez que pulsa el logo.
        if ($user !== null && ! self::isForMaintenance() && ! CuadroCruce::canAccess() && TableroTalentoHumano::canAccess()) {
            $this->redirect(TableroTalentoHumano::getUrl());

            return;
        }

        // La cuenta de almacén, igual: a su tablero.
        if ($user !== null && ! self::isForMaintenance() && TableroAlmacen::canAccess()) {
            $this->redirect(TableroAlmacen::getUrl());

            return;
        }

        // La Dirección de Producción, que solo consulta: al Dashboard, con la producción
        // del mes arriba (antes que los hallazgos, que también ve).
        if ($user !== null && ! self::isForMaintenance() && ! $user->is_super_admin && $user->checkPermissionTo('production.view')) {
            $this->redirect(Dashboard::getUrl());

            return;
        }

        // Las cuentas de SST y de producción: a su tablero de hallazgos.
        if ($user !== null && ! self::isForMaintenance() && TableroSst::canAccess()) {
            $this->redirect(TableroSst::getUrl());

            return;
        }

        // La gerencia: a su tablero de Dirección.
        if ($user !== null && ! self::isForMaintenance() && ! $user->is_super_admin && TableroDireccion::canAccess()) {
            $this->redirect(TableroDireccion::getUrl());

            return;
        }

        // La Directora Administrativa: a su cuadro cruce, el resumen de su Excel.
        if ($user !== null && ! self::isForMaintenance() && CuadroCruce::canAccess()) {
            $this->redirect(CuadroCruce::getUrl());

            return;
        }

        // Su auxiliar: a los despachos, donde lleva las facturas.
        if ($user !== null && ! self::isForMaintenance() && SalesDispatchResource::canViewAny()) {
            $this->redirect(SalesDispatchResource::getUrl('index'));

            return;
        }

        if ($user === null || session()->get(self::LANDING_REDIRECT_KEY, false)) {
            return;
        }

        session()->put(self::LANDING_REDIRECT_KEY, true);

        if ($user->hasAnyRole(self::DASHBOARD_LANDING_ROLES)) {
            $this->redirect(Dashboard::getUrl());
        }
    }

    /**
     * Expose the portal snapshot as a plain view variable ($home) rather than a
     * public Livewire property: HomePageData is a custom DTO and Livewire only
     * serializes primitives/arrays/models. Passing it through getViewData()
     * keeps the page free of Livewire hydration of unsupported types. The
     * underlying sections are cached in the service, so rebuilding per render
     * is cheap.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();
        $service = new HomePageService($tenant->id);

        // Read-only calls so the HERO copy can reflect the live state — the
        // service itself is untouched (results are cached).
        $attention = $service->attentionRequired($tenant->slug);
        $status = $service->heroStatus($attention);

        return [
            'home' => $service->snapshot(
                $tenant->slug,
                $this->buildHero($user, $tenant, $attention, $status),
                $user?->id,
            ),
        ];
    }

    /**
     * Assemble the per-user HERO greeting context. Kept on the page (not the
     * cached service) because it is user-specific. Produces a written-for-you
     * greeting: first name, human-readable role, an elegant date, and a natural
     * status sentence chosen from a small catalogue (so it never feels robotic).
     *
     * @param  array<int, array<string, mixed>>  $attention
     * @param  array{message: string, tone: string}  $status
     * @return array<string, mixed>
     */
    private function buildHero(mixed $user, mixed $tenant, array $attention, array $status): array
    {
        $hour = (int) now()->format('H');

        $greeting = match (true) {
            $hour < 12 => 'Buenos días',
            $hour < 19 => 'Buenas tardes',
            default => 'Buenas noches',
        };

        $firstName = Str::of((string) ($user?->name ?? ''))->trim()->before(' ')->value() ?: null;

        return [
            'greeting' => $greeting,
            'name' => $firstName,
            'role' => $this->humanizeRole($user?->getRoleNames()->first()),
            'company' => $tenant->name,
            'date_human' => now()->translatedFormat('l, d \d\e F \d\e Y'),
            'iso_time' => now()->toIso8601String(),
            'headline' => $this->heroHeadline($status['tone'], $attention),
            'tone' => $status['tone'],
        ];
    }

    /**
     * Turn a permission-role slug into a human label, generically.
     * "administrador-general" → "Administrador General"; "maintenance-manager"
     * → "Maintenance Manager". Falls back to a sensible default.
     */
    private function humanizeRole(?string $slug): string
    {
        if (blank($slug)) {
            return 'Administrador';
        }

        return Role::humanizeName($slug);
    }

    /**
     * Pick a natural status sentence from a small catalogue, varying by state so
     * the HERO never repeats the exact same phrase. The counts come from the
     * already-computed attention cards.
     *
     * @param  array<int, array<string, mixed>>  $attention
     */
    private function heroHeadline(string $tone, array $attention): string
    {
        $byKey = collect($attention)->keyBy('key');

        $catalogue = [
            'brand' => [
                'La operación se encuentra estable. No hay incidentes críticos registrados.',
                'Todo en orden por ahora — nada requiere tu atención.',
                'Sin novedades críticas: la planta opera con normalidad.',
            ],
            'warning' => [
                'Hoy tienes {n} {items} que requieren tu atención.',
                'Hay {n} {items} esperando tu revisión.',
                '{n} {items} necesitan que les eches un vistazo.',
            ],
            'danger' => [
                '{n} {alerts} {require} tu acción inmediata.',
                'Atención: {n} {alerts} {require} intervención ahora.',
            ],
        ];

        $sentence = Arr::random($catalogue[$tone] ?? $catalogue['brand']);

        if ($tone === 'warning') {
            $count = (int) ($byKey['equipos_parados']['count'] ?? 0)
                + (int) ($byKey['pending_issue_reports']['count'] ?? 0);

            return strtr($sentence, [
                '{n}' => $count,
                '{items}' => $count === 1 ? 'asunto' : 'asuntos',
            ]);
        }

        if ($tone === 'danger') {
            $count = (int) ($byKey['critical_alerts']['count'] ?? 0);

            return strtr($sentence, [
                '{n}' => $count,
                '{alerts}' => $count === 1 ? 'alerta crítica' : 'alertas críticas',
                '{require}' => $count === 1 ? 'requiere' : 'requieren',
            ]);
        }

        return $sentence;
    }

    /** Hide the default page heading — the HERO is the visual header. */
    public function getHeading(): string
    {
        return '';
    }

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }
}
