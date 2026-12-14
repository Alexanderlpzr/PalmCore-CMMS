<?php

namespace App\Providers\Filament;

use App\Filament\Auth\EditProfile;
use App\Filament\AvatarProviders\InitialsAvatarProvider;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Notificaciones;
use App\Filament\Pages\Porteria;
use App\Http\Middleware\CheckTenantSubscription;
use App\Http\Middleware\EnforceTwoFactor;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\SyncSpatieTeamId;
use App\Livewire\Notifications\Campana;
use App\Models\Tenant;
use App\Support\FrondaPalette;
use App\Support\MenuSearch;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            // Cada usuario cambia aquí su propia contraseña, y es la única pantalla que
            // se abre a quien entró con una temporal (ver EnsurePasswordIsChanged).
            ->profile(EditProfile::class)
            // Doble factor con app (Google Authenticator, Microsoft Authenticator…): se
            // configura en el perfil y Filament lo pide al ingresar. «isRequired» solo
            // registra la página de configuración obligatoria; a quién se le exige lo
            // decide EnforceTwoFactor, que Filament pone en cada página.
            ->multiFactorAuthentication(
                [AppAuthentication::make()->recoverable()->brandName('Fronda')],
                isRequired: true,
            )
            ->multiFactorAuthenticationRequiredMiddlewareName(EnforceTwoFactor::class)
            ->brandName('PAJUIL CMMS')
            ->brandLogo(branding_asset('images/logo.png'))
            ->brandLogoHeight('4rem')
            ->favicon(branding_asset('images/isotipo.png'))
            // Custom theme (HOME-2.1) — compiles the bespoke Tailwind utilities
            // used by the Inicio portal and custom resource views, which the
            // default Filament stylesheet does not ship.
            ->viteTheme('resources/css/filament/admin/theme.css')
            // Permanent impersonation banner — rendered on every panel page while
            // a Super Admin is impersonating another user (ADMIN-2).
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): View => view('filament.impersonation-banner'),
            )
            // La barra fina de arriba mientras se abre otra página: las que calculan el
            // corte tardan, y sin ella parece que el clic no hizo nada.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): View => view('filament.page-loading-bar'),
            )
            // Subscription status banner — shown for trial, read_only, and suspended tenants.
            // Healthy active tenants see no banner; expiring-soon uses a Filament notification.
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): View => view('filament.subscription-banner'),
            )
            // Paleta alineada con los tokens compartidos (app/Support/FrondaPalette.php
            // · resources/css/fronda-tokens.css) para que Filament, Ops y Mobile se
            // lean como un solo producto. El primario es el verde exacto del logo.
            //
            // Se pasa la rampa completa en vez de Color::hex(): ese helper solo toma
            // el TONO del color y le impone la curva de luminosidad de Filament, así
            // que el botón nunca habría sido el verde del logo. `success` comparte la
            // rampa del primario a propósito — verde de marca y verde de éxito son el
            // mismo color, y tener dos verdes distintos era parte del ruido visual.
            ->colors([
                'primary' => FrondaPalette::Brand,
                'success' => FrondaPalette::Brand,
                'gray' => Color::Slate,
                'info' => Color::Blue,
                'warning' => Color::Amber,
                'danger' => Color::Red,
            ])
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            // Without this, every "reporte listo para descargar" notification
            // sent via ->sendToDatabase() (Excel/PDF export jobs, webhooks,
            // etc.) is stored correctly but has no UI surface at all — no bell
            // icon, no polling, nothing. Users saw the initial "Generando..."
            // toast and then nothing ever again, even though the file existed.
            //
            // La campana es la de Fronda: muestra también los avisos guardados para la app
            // móvil (alertas, OT, stock, preventivos), que la de Filament no veía, y cada
            // uno se marca leído o no leído. Revisa cada 30 s.
            ->databaseNotifications(livewireComponent: Campana::class)
            ->databaseNotificationsPolling('30s')
            // El centro de notificaciones, también desde el menú del usuario. Solo donde hay
            // empresa a la vista: el Perfil no la tiene, y armar el enlace sin ella tumbaba
            // la página con un 500 (2026-11-10).
            ->userMenuItems([
                'notificaciones' => Action::make('notificaciones')
                    ->label('Mis notificaciones')
                    ->icon('heroicon-o-bell')
                    ->visible(fn (): bool => Filament::getTenant() !== null)
                    ->url(fn (): ?string => Filament::getTenant() !== null ? Notificaciones::getUrl() : null),
            ])
            // El menú se pliega a iconos para que las tablas tengan todo el ancho (2026-12-12).
            // Plegado queda un icono por módulo —por eso cada grupo lleva el suyo, sin
            // repetir—: el nombre sale al pasar el mouse y un clic abre sus opciones. Cada
            // navegador recuerda cómo se dejó.
            ->sidebarCollapsibleOnDesktop()
            // Orden maestro del menú (UX-3). Ordenado por frecuencia de uso
            // operativo real: el ciclo de mantenimiento diario primero, la
            // administración esporádica al final.
            //
            // La lista tiene que nombrar **todos** los grupos que use algún recurso.
            // Filament pinta los no declarados *antes* de los declarados, así que un
            // grupo olvidado no cae al final: se cuela arriba del todo y deshace este
            // orden. Es lo que pasó con «Gestión de Activos», que quedó por delante de
            // Mantenimiento porque aquí figuraba «Estructura Operativa», un nombre que
            // ningún recurso usaba ya. Hay un test que vigila que no vuelva a pasar.
            ->navigationGroups([
                NavigationGroup::make('Portal de Inicio')->icon(Heroicon::OutlinedPhoto),
                NavigationGroup::make('Dirección')->icon(Heroicon::OutlinedBuildingLibrary),
                NavigationGroup::make('Mantenimiento')->icon(Heroicon::OutlinedWrenchScrewdriver),
                NavigationGroup::make('Centro de Alertas')->icon(Heroicon::OutlinedBellAlert),
                NavigationGroup::make('Indicadores')->icon(Heroicon::OutlinedChartBar),
                NavigationGroup::make('Gestión de Activos')->icon(Heroicon::OutlinedCog6Tooth),
                NavigationGroup::make('Inventario')->icon(Heroicon::OutlinedArchiveBox),
                NavigationGroup::make('Seguridad y Salud en el Trabajo')->icon(Heroicon::OutlinedShieldCheck),
                NavigationGroup::make('Comercial')->icon(Heroicon::OutlinedTruck),
                NavigationGroup::make('Producción')->icon(Heroicon::OutlinedBeaker),
                // Talento Humano por momento del trabajo: lo de cada día, el cierre del corte y
                // lo que se configura una vez.
                NavigationGroup::make('Talento Humano · Día a día')->icon(Heroicon::OutlinedClock),
                NavigationGroup::make('Talento Humano · Cierre del corte')->icon(Heroicon::OutlinedBanknotes),
                NavigationGroup::make('Talento Humano · Personal y ajustes')->icon(Heroicon::OutlinedUsers),
                NavigationGroup::make('Administración')->icon(Heroicon::OutlinedKey),
            ])
            // El buscador del menú, debajo de la empresa.
            ->renderHook(
                PanelsRenderHook::TENANT_MENU_AFTER,
                fn (): View => view('filament.menu-buscador', ['palabras' => MenuSearch::keywords()]),
            )
            // Acceso rápido a la puerta, arriba del menú, para quien marca entradas y
            // salidas. El superadministrador ya tiene «Portería» en el menú.
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn (): View|string => Porteria::canAccess() && ! auth()->user()?->is_super_admin
                    ? view('filament.menu-acceso', [
                        'label' => 'Escanear carné',
                        'url' => Porteria::getUrl(),
                        'icon' => Heroicon::OutlinedQrCode,
                        'class' => 'bg-primary-600 px-3 py-3 text-sm font-semibold text-white shadow-sm hover:bg-primary-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 dark:bg-primary-500 dark:hover:bg-primary-400',
                    ])
                    : '',
            )
            // Abre solo el grupo de la pantalla donde se está: son 66 opciones.
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_END,
                fn (): View => view('filament.menu-plegado'),
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_END,
                // El enlace se pinta con el color del panel al que lleva (petróleo),
                // no con un violeta que no está en el logo.
                fn (): View|string => auth()->user()?->is_super_admin
                    ? view('filament.menu-acceso', [
                        'label' => 'Panel de Plataforma',
                        'url' => url('/platform'),
                        'icon' => Heroicon::OutlinedArrowRightEndOnRectangle,
                        'class' => 'bg-petrol-50 px-3 py-2 text-xs font-medium text-petrol-700 hover:bg-petrol-100 hover:text-petrol-800 dark:bg-white/5 dark:text-petrol-200 dark:hover:bg-white/10 dark:hover:text-white',
                    ])
                    : '',
            )
            ->tenant(Tenant::class, slugAttribute: 'slug')
            ->tenantMiddleware([
                SyncSpatieTeamId::class,
                CheckTenantSubscription::class,
            ], isPersistent: true)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            // Inicio (portal de entrada) y Dashboard (analítica) se auto-descubren
            // desde App\Filament\Pages — Inicio ocupa la raíz, Dashboard vive en /dashboard.
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnsurePasswordIsChanged::class,
            ]);
    }
}
