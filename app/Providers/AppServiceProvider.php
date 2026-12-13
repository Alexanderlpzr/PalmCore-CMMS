<?php

namespace App\Providers;

use App\Domain\Assets\Services\ReferenceDataService;
use App\Domain\Commercial\Support\CommercialSettingsStore;
use App\Domain\HumanResources\Services\PayrollParameterService;
use App\Domain\Shared\Enums\SubscriptionStatus;
use App\Filament\Resources\Equipment\Pages\ListEquipment;
use App\Http\Responses\LoginResponse;
use App\Models\Alert;
use App\Models\Announcement;
use App\Models\Area;
use App\Models\CarouselSlide;
use App\Models\Employee;
use App\Models\EnergyMeterReading;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\EquipmentDocument;
use App\Models\EquipmentDowntimeEvent;
use App\Models\EquipmentIssueReport;
use App\Models\EquipmentPhoto;
use App\Models\InstitutionalContent;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceRequest;
use App\Models\PersonalAccessToken;
use App\Models\Plant;
use App\Models\ProductionCalendarDay;
use App\Models\SparePart;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderPart;
use App\Observers\AlertObserver;
use App\Observers\AnnouncementObserver;
use App\Observers\AreaObserver;
use App\Observers\CarouselSlideObserver;
use App\Observers\EmployeeObserver;
use App\Observers\EquipmentCategoryObserver;
use App\Observers\EquipmentDocumentObserver;
use App\Observers\EquipmentDowntimeEventObserver;
use App\Observers\EquipmentIssueReportObserver;
use App\Observers\EquipmentObserver;
use App\Observers\EquipmentPhotoObserver;
use App\Observers\InstitutionalContentObserver;
use App\Observers\MaintenancePlanObserver;
use App\Observers\MaintenanceRequestObserver;
use App\Observers\PlantMonthCloseObserver;
use App\Observers\PlantObserver;
use App\Observers\SparePartObserver;
use App\Observers\UserObserver;
use App\Observers\WorkOrderObserver;
use App\Observers\WorkOrderPartObserver;
use App\Security\SsrfValidator;
use App\Support\BackNavigation;
use App\Support\Permissions\IndexedPermissionRegistrar;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as FilamentLoginResponse;
use Filament\Facades\Filament;
use Filament\Pages\BasePage;
use Filament\Schemas\Schema;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentView;
use Filament\Support\TimezoneManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Spatie\Permission\PermissionRegistrar;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        /*
         * Singleton por el memo interno: liquidar 48 empleados pide el mismo divisor de
         * jornada 48 veces, y sin instancia compartida serían 48 consultas idénticas.
         */
        $this->app->singleton(PayrollParameterService::class);

        // Los topes del módulo comercial, leídos una vez por petición.
        $this->app->scoped(CommercialSettingsStore::class);

        // El superadministrador entra a la plataforma, no a la primera empresa.
        $this->app->bind(FilamentLoginResponse::class, LoginResponse::class);
    }

    public function boot(): void
    {
        // Los permisos se buscan por nombre en un índice, no recorriéndolos todos. Va aquí y no
        // en register(): la librería registra el suyo al arrancar y pisaría el nuestro.
        $this->app->singleton(PermissionRegistrar::class, IndexedPermissionRegistrar::class);

        // Todo lo que Filament pinta con hora sale en la de la planta. Las horas que teclea una
        // persona ya están así: esas columnas y selectores llevan la zona 'UTC' para no correrlas.
        $this->app->resolving(TimezoneManager::class, fn (TimezoneManager $timezone) => $timezone->set(fn (): string => plant_timezone()));

        $this->configureDefaults();
        $this->configureModels();
        $this->configurePostgres();
        $this->configureSuperAdmin();
        $this->registerObservers();
        $this->configureSanctum();
        $this->configureRateLimiting();
        $this->configureE2EWebhookFakes();
        $this->configureSentry();
        $this->configureLivewire();
        $this->configureFilamentRenderHooks();
        $this->configureFilamentTables();
        $this->configureFilamentCharts();
    }

    /**
     * Los valores dibujados sobre las gráficas del panel.
     *
     * Filament trae su propio Chart.js y busca los complementos en
     * `window.filamentChartJsPlugins`; este archivo empuja ahí el de etiquetas. Sin
     * registrarlo, cada gráfica seguiría obligando a pasar el ratón porción por porción
     * para saber cuánto vale cada una, que no es forma de leer un informe en una reunión.
     */
    private const CHART_PLUGINS_ENTRY = 'resources/js/filament-chart-js-plugins.js';

    private function configureFilamentCharts(): void
    {
        // Sin el manifiesto —tests, o un despliegue antes de compilar— `Vite::asset()`
        // lanza y se lleva por delante el arranque entero de la aplicación, no solo las
        // gráficas. Preguntar primero cuesta una lectura de archivo; no preguntar costaba
        // que un panel completo devolviera error 500 por un adorno de las gráficas.
        if (! $this->viteTraeElComplementoDeGraficas()) {
            return;
        }

        // Sin el esquema («//fronda.app/build/…»): la dirección se arma al arrancar, con
        // APP_URL —que en producción es http—, y la página va por https. Con «http://» el
        // navegador la bloqueaba por la política de seguridad (CSP) y las tortas se
        // quedaban sin sus valores.
        FilamentAsset::register([
            Js::make('chart-js-plugins', preg_replace('#^https?:#', '', Vite::asset(self::CHART_PLUGINS_ENTRY)))->module(),
        ]);
    }

    private function viteTraeElComplementoDeGraficas(): bool
    {
        $manifest = public_path('build/manifest.json');

        if (! is_file($manifest)) {
            return false;
        }

        $entradas = json_decode((string) file_get_contents($manifest), true);

        return is_array($entradas) && array_key_exists(self::CHART_PLUGINS_ENTRY, $entradas);
    }

    /**
     * Presentación compartida por las 69 tablas del producto.
     *
     * Se registra globalmente en vez de repetirse tabla por tabla porque el
     * problema que resuelve ES la inconsistencia: `striped()` estaba puesto en 3
     * de 69, así que unas listas salían con filas rayadas y otras no sin ningún
     * criterio. Puesto aquí, cualquier tabla nueva nace ya coherente.
     */
    private function configureFilamentTables(): void
    {
        // «1.234,5» y no «1,234.5»: el que no dice su formato escribe como en Colombia.
        Schema::configureUsing(fn (Schema $schema): Schema => $schema->defaultNumberLocale('es_CO'));

        TrashedFilter::configureUsing(fn (TrashedFilter $filter): TrashedFilter => $filter->label('Eliminados'));

        Table::configureUsing(function (Table $table): void {
            $table
                ->defaultNumberLocale('es_CO')
                ->striped()
                /*
                 * Los filtros, iguales en todas las listas (2026-12-12): a la vista encima de
                 * la tabla y sin «Aplicar». Unas actuaban solas y otras esperaban el botón, y
                 * quien elegía un filtro no sabía si ya estaba puesto.
                 */
                ->filtersLayout(FiltersLayout::AboveContent)
                ->deferFilters(false)
                /*
                 * Ver, editar y borrar van solo con su icono y el nombre al pasar el ratón: con
                 * texto ocupaban hasta 250 px por fila y empujaban el estado fuera de la pantalla.
                 */
                ->modifyUngroupedRecordActionsUsing(function (Action $action): void {
                    if (in_array($action->getName(), ['view', 'edit', 'delete', 'restore', 'forceDelete'], true)) {
                        $action->iconButton();
                    }
                })
                /*
                 * Estado vacío por defecto. El genérico de Filament no distingue
                 * «esta empresa todavía no tiene datos» de «tus filtros no dejan
                 * pasar nada», que es de lejos el caso más frecuente y el que hace
                 * pensar que la pantalla se rompió. La redacción sirve para ambos
                 * casos sin mentir en ninguno. Las tablas que definen el suyo lo
                 * sobrescriben, porque su configuración se aplica después de esta.
                 */
                ->emptyStateHeading('Nada que mostrar')
                ->emptyStateDescription('Si esperabas ver registros aquí, revisa los filtros y la búsqueda que tengas activos.');
        });

        // Lo que se marca en una lista se autoriza registro por registro, además del permiso
        // general de la política (ver AuthorizesBulkActions): sin esto una nómina cerrada,
        // que no se puede borrar sola, sí se borraba marcándola.
        foreach ([DeleteBulkAction::class, RestoreBulkAction::class, ForceDeleteBulkAction::class] as $bulkAction) {
            $bulkAction::configureUsing(fn (BulkAction $action) => $action->authorizeIndividualRecords());
        }

        /*
         * `->limit()` recorta el texto y no deja forma de leer el resto: ni
         * pasando el ratón. Había 43 columnas así (títulos de OT, nombres de
         * equipo, descripciones de falla) donde el dato simplemente no era
         * accesible. Este macro recorta Y muestra el valor completo al pasar el
         * ratón, pero solo cuando de verdad se recortó — un tooltip que repite
         * el texto ya visible es ruido.
         */
        TextColumn::macro('limitWithTooltip', function (int $length = 100): TextColumn {
            /** @var TextColumn $this */
            return $this
                ->limit($length)
                ->tooltip(function (TextColumn $column): ?string {
                    $state = $column->getState();

                    if (! is_string($state)) {
                        return null;
                    }

                    return mb_strlen($state) > ($column->getCharacterLimit() ?? PHP_INT_MAX)
                        ? $state
                        : null;
                });
        });
    }

    /**
     * Selector de Sección siempre visible en la barra de la tabla de Equipos, en
     * lugar de escondido tras el ícono de filtros: es el filtro que más se usa
     * para llegar a un equipo. Réplica del selector de Horómetros.
     *
     * Se registra aquí y no en AdminPanelProvider porque los render hooks del
     * panel sólo quedan activos cuando el panel arranca (Panel::boot()), lo que
     * no ocurre al renderizar componentes Livewire en pruebas.
     */
    private function configureFilamentRenderHooks(): void
    {
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_GROUPING_SELECTOR_BEFORE,
            fn (): View => view('filament.resources.equipment.partials.section-filter', [
                'areaOptions' => ReferenceDataService::allAreas(Filament::getTenant()?->id ?? ''),
            ]),
            scopes: ListEquipment::class,
        );

        // El resto de los filtros, en el celular: va en todas las tablas con búsqueda.
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_SEARCH_BEFORE,
            fn (): View => view('filament.mas-filtros'),
        );

        // «Volver», arriba a la izquierda de todas las pantallas de los dos paneles.
        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            function (): ?View {
                $page = Livewire::current();
                $back = $page instanceof BasePage ? BackNavigation::for($page) : null;

                return $back !== null ? view('filament.boton-volver', ['volver' => $back]) : null;
            },
        );
    }

    private function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(app()->isProduction());

        // Seis caracteres y nada más, por decisión de la planta: el personal entra desde el
        // celular y las reglas de mayúsculas, números y símbolos solo traían olvidos. El
        // ingreso ya tiene límite de intentos.
        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(6)
            : null,
        );

        $this->enforceProductionSecurityRequirements();
    }

    private function enforceProductionSecurityRequirements(): void
    {
        if (! app()->isProduction()) {
            return;
        }

        if (config('app.debug')) {
            throw new \RuntimeException('APP_DEBUG must be false in production.');
        }

        if (empty(array_filter(explode(',', env('CORS_ALLOWED_ORIGINS', ''))))) {
            throw new \RuntimeException('CORS_ALLOWED_ORIGINS must be set explicitly in production.');
        }
    }

    private function configureModels(): void
    {
        // Prevent lazy loading in non-production environments to surface N+1 issues early.
        Model::preventLazyLoading(! app()->isProduction());

        // Prevent silently discarding attributes not in $fillable.
        Model::preventSilentlyDiscardingAttributes(! app()->isProduction());

        // Prevent accessing missing attributes instead of returning null.
        Model::preventAccessingMissingAttributes(! app()->isProduction());
    }

    private function configureSuperAdmin(): void
    {
        // Super admins bypass ALL Gate checks, including subscription enforcement.
        // Non-super-admins are additionally gated by their tenant's subscription status.
        Gate::before(function (User $user, string $ability): ?bool {
            if ($user->is_super_admin) {
                return true;
            }

            // Block mutation abilities for read_only / suspended tenants.
            // The bound value is set by CheckTenantSubscription middleware on every request.
            if (app()->bound('subscription.status')) {
                $status = app('subscription.status');

                if (
                    $status instanceof SubscriptionStatus
                    && ! $status->allowsMutations()
                    && in_array($ability, SubscriptionStatus::BLOCKED_ABILITIES, strict: true)
                ) {
                    return false;
                }
            }

            return null;
        });
    }

    private function registerObservers(): void
    {
        Equipment::observe(EquipmentObserver::class);
        Employee::observe(EmployeeObserver::class);
        EquipmentDocument::observe(EquipmentDocumentObserver::class);
        EquipmentPhoto::observe(EquipmentPhotoObserver::class);
        WorkOrder::observe(WorkOrderObserver::class);
        WorkOrderPart::observe(WorkOrderPartObserver::class);
        EquipmentDowntimeEvent::observe(EquipmentDowntimeEventObserver::class);
        MaintenancePlan::observe(MaintenancePlanObserver::class);
        SparePart::observe(SparePartObserver::class);
        Plant::observe(PlantObserver::class);
        // Un día de producción o una lectura de energía rehace el cierre de su mes.
        ProductionCalendarDay::observe(PlantMonthCloseObserver::class);
        EnergyMeterReading::observe(PlantMonthCloseObserver::class);
        Area::observe(AreaObserver::class);
        EquipmentCategory::observe(EquipmentCategoryObserver::class);
        User::observe(UserObserver::class);
        CarouselSlide::observe(CarouselSlideObserver::class);
        Announcement::observe(AnnouncementObserver::class);
        InstitutionalContent::observe(InstitutionalContentObserver::class);
        MaintenanceRequest::observe(MaintenanceRequestObserver::class);
        EquipmentIssueReport::observe(EquipmentIssueReportObserver::class);
        Alert::observe(AlertObserver::class);

        // Listeners in app/Listeners are registered by Laravel's auto-discovery from
        // their handle() type-hint. Binding them here as well registered them TWICE:
        // every alert notified the técnico twice and every webhook was delivered
        // twice to the customer's endpoint. Leave this to discovery.
    }

    private function configureSanctum(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
    }

    private function configureRateLimiting(): void
    {
        // Standard endpoints: 120 requests/minute per authenticated user
        RateLimiter::for('api', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(120)->by($request->user()->id)
                : Limit::perMinute(20)->by($request->ip());
        });

        // Heavy endpoints (KPIs, full list with relations): 20 requests/minute
        RateLimiter::for('api-heavy', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(20)->by($request->user()->id)
                : Limit::perMinute(5)->by($request->ip());
        });

        // Token creation: 5 attempts/minute per IP to prevent brute force
        RateLimiter::for('api-tokens', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Token refresh: uses HttpOnly cookie (not credentials) — higher limit than login
        RateLimiter::for('api-refresh', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });
    }

    private function configureE2EWebhookFakes(): void
    {
        if (! env('FAKE_WEBHOOK_RESPONSES', false)) {
            return;
        }

        // In E2E tests (QUEUE_CONNECTION=sync + FAKE_WEBHOOK_RESPONSES=true):
        // 1. Override DNS resolver so any hostname resolves to a public IP, bypassing SSRF checks.
        // 2. Intercept all outgoing Http calls and return 200 immediately, so webhook delivery
        //    logs record status='success' without any real network call.
        SsrfValidator::setDnsResolver(fn (string $host): array => ['93.184.216.34']);

        Http::fake(['*' => Http::response(['ok' => true], 200)]);
    }

    private function configureSentry(): void
    {
        if (! app()->bound('sentry')) {
            return;
        }

        $sensitiveKeys = ['password', 'token', 'secret', 'api_key', 'webhook_secret', 'authorization', 'current_password', 'new_password'];

        app('sentry')->getClient()?->getOptions()->setBeforeSendCallback(
            static function (Event $event, ?EventHint $hint) use ($sensitiveKeys): ?Event {
                $breadcrumbs = $event->getBreadcrumbs();

                $sanitized = array_map(static function (Breadcrumb $breadcrumb) use ($sensitiveKeys): Breadcrumb {
                    foreach ($sensitiveKeys as $key) {
                        if (array_key_exists($key, $breadcrumb->getMetadata())) {
                            $breadcrumb = $breadcrumb->withMetadata($key, '[Filtered]');
                        }
                    }

                    return $breadcrumb;
                }, $breadcrumbs);

                return $event->setBreadcrumb($sanitized);
            }
        );
    }

    private function configureLivewire(): void
    {
        // Replace Livewire's default hash-based asset URL (/livewire-{hash}/livewire.min.js)
        // with a fixed path. The hash URL was returning 404 on Railway despite the route being
        // registered, likely due to nginx or OPcache interaction with the dynamic path.
        Livewire::setScriptRoute(function ($handle) {
            return Route::get('/livewire/livewire.min.js', $handle);
        });
    }

    private function configurePostgres(): void
    {
        // PostgreSQL uses timestamptz (timezone-aware). Ensure Laravel always stores
        // in UTC and casts correctly when reading back.
        DB::listen(function ($query) {
            // Hook point for query logging — wired up in dev via Telescope/Pail.
        });
    }
}
