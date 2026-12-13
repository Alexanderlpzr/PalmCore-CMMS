<?php

namespace App\Providers\Filament;

use App\Filament\Auth\EditProfile;
use App\Filament\AvatarProviders\InitialsAvatarProvider;
use App\Filament\Pages\Auth\Login;
use App\Filament\Platform\Widgets\ServerHistoryChart;
use App\Http\Middleware\EnforceTwoFactor;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\RedirectNonSuperAdminsToAdminPanel;
use App\Livewire\Notifications\Campana;
use App\Support\FrondaPalette;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class PlatformPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('platform')
            ->path('platform')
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
            ->brandName('PAJUIL · Plataforma')
            ->brandLogo(branding_asset('images/logo.png'))
            ->brandLogoHeight('4rem')
            ->favicon(branding_asset('images/isotipo.png'))
            // Sin esto, las clases de Tailwind escritas a mano en las páginas de
            // plataforma (dashboard, respaldos, colas, logs) nunca se compilaban: la
            // hoja de estilos por defecto de Filament solo incluye las utilidades que
            // el propio Filament usa. El panel se veía como texto plano sin tarjetas,
            // sin colores ni bordes, porque el CSS que las respaldaba no existía. El
            // panel `admin` ya resolvió este mismo problema — ver su propio
            // ->viteTheme() en AdminPanelProvider.
            ->viteTheme('resources/css/filament/platform/theme.css')
            // La plataforma sigue distinguiéndose a simple vista del panel admin,
            // pero con el otro color del logo (el petróleo del engranaje) en vez de
            // un violeta ajeno a la marca. Verde = operación, petróleo = plataforma.
            ->colors([
                'primary' => FrondaPalette::Petrol,
                'success' => FrondaPalette::Brand,
                'gray' => Color::Slate,
                'info' => Color::Blue,
                'warning' => Color::Amber,
                'danger' => Color::Red,
            ])
            // Local data-URI initials avatars — keeps the strict CSP (no
            // ui-avatars.com request) consistent with the admin panel.
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            // La misma campana del panel admin. Los avisos de la plataforma —una copia de
            // seguridad que falla, el scheduler muerto— son para el superadministrador, y
            // aquí, donde entra, no tenía dónde verlos (2026-12-12).
            ->databaseNotifications(livewireComponent: Campana::class)
            ->databaseNotificationsPolling('30s')
            // Cuatro grupos, en el orden en que se usan: las empresas y su gente todos
            // los días; quién entró, de vez en cuando; la salud del sistema cuando algo
            // falla; y el contenido de las portadas, casi nunca. Antes eran seis grupos
            // para doce secciones, varios con una sola entrada y nombres técnicos
            // («Observabilidad», «Contenido CMS») que había que saber traducir.
            ->navigationGroups([
                NavigationGroup::make('Clientes'),
                NavigationGroup::make('Palmo'),
                NavigationGroup::make('Seguridad'),
                NavigationGroup::make('Sistema'),
                NavigationGroup::make('Contenido'),
            ])
            // Palmo (calculadora R-100) vive fuera de los paneles, en /r100: estas
            // entradas solo llevan a ella. El precio, el uso y los interesados se
            // ven en /r100/admin, que también exige super admin.
            ->navigationItems([
                NavigationItem::make('Precio, uso e interesados')
                    ->group('Palmo')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->url(fn (): string => route('r100.admin'))
                    ->sort(1),
                NavigationItem::make('Ver la calculadora')
                    ->group('Palmo')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(fn (): string => route('r100.calculator'), shouldOpenInNewTab: true)
                    ->sort(2),
            ])
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_END,
                // Igual que el enlace inverso en AdminPanelProvider: se pinta con el
                // color del panel de destino (el verde de operación).
                fn (): string => '<div class="p-2"><a href="/admin" class="block text-xs text-center text-brand-700 hover:text-brand-800 dark:text-brand-300 dark:hover:text-brand-200 font-medium py-2 px-3 bg-brand-50 hover:bg-brand-100 dark:bg-brand-400/10 dark:hover:bg-brand-400/20 rounded-lg transition-colors">← Panel Admin</a></div>',
            )
            ->discoverResources(in: app_path('Filament/Platform/Resources'), for: 'App\Filament\Platform\Resources')
            ->discoverPages(in: app_path('Filament/Platform/Pages'), for: 'App\Filament\Platform\Pages')
            ->widgets([])
            // La gráfica de «Servidor» se pinta dentro de su página, no en un tablero.
            ->livewireComponents([ServerHistoryChart::class])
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
                // Primero se manda a su panel a quien no es superadministrador;
                // EnsureSuperAdmin queda detrás para todo lo que no sea abrir una página.
                RedirectNonSuperAdminsToAdminPanel::class,
                EnsureSuperAdmin::class,
                EnsurePasswordIsChanged::class,
            ]);
    }
}
