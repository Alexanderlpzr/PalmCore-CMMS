<?php

namespace App\Support;

use App\Models\MenuFavorite;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;

/**
 * El menú lateral de la planta (2026-12-13): lo suelto arriba, los módulos en tres secciones y
 * las pantallas que cada persona marcó como favoritas.
 *
 * Qué ve cada quien lo decide Filament con los permisos de cada pantalla; aquí solo se
 * acomoda. Un módulo del que la persona ve una sola pantalla se abre directo, sin desplegar.
 *
 * @phpstan-type Option array{key: string, label: string, url: string, icon: mixed, badge: ?string, color: ?string, active: bool, new_tab: bool, stage: ?string, keywords: string}
 * @phpstan-type Module array{label: string, icon: mixed, options: list<Option>, direct: bool, active: bool, open: bool, count: int, color: ?string}
 */
class MainMenu
{
    /**
     * Sección => módulo => icono. Plegado, el icono es lo único que distingue un módulo de
     * otro: no se repite. Todo módulo que use una pantalla va aquí, o sus
     * pantallas no salen en el menú; hay una prueba que lo vigila.
     *
     * @var array<string, array<string, Heroicon>>
     */
    private const array SECTIONS = [
        'Trabajo diario' => [
            'Mantenimiento' => Heroicon::OutlinedWrenchScrewdriver,
            'Inventario' => Heroicon::OutlinedArchiveBox,
            'Producción' => Heroicon::OutlinedBeaker,
            'Comercial' => Heroicon::OutlinedTruck,
            'Talento Humano' => Heroicon::OutlinedUsers,
            'Seguridad y salud' => Heroicon::OutlinedShieldCheck,
        ],
        'Resultados' => [
            'Dirección' => Heroicon::OutlinedBuildingLibrary,
            'Indicadores' => Heroicon::OutlinedChartBar,
        ],
        'Configuración' => [
            'Equipos y planta' => Heroicon::OutlinedCog6Tooth,
            'Administración' => Heroicon::OutlinedKey,
        ],
    ];

    /**
     * Talento Humano tiene quince pantallas: dentro del módulo van por momento del trabajo,
     * según la decena de su orden (1–9, 11–19, 21–29).
     *
     * @var array<string, list<string>>
     */
    private const array STAGES = [
        'Talento Humano' => ['Día a día', 'Cierre del corte', 'Personal y ajustes'],
    ];

    /**
     * Como la gente le dice a cada pantalla, para que el buscador la encuentre.
     *
     * @var array<string, string>
     */
    private const array KEYWORDS = [
        'maintenance/issue-report/issue-reports' => 'daños fallas averías',
        'maintenance/work-order/work-orders' => 'ot ots trabajos',
        'maintenance/maintenance-plan/maintenance-plans' => 'preventivos',
        'downtime/downtime-events' => 'paros detenciones',
        'meter-readings' => 'lecturas horas trabajadas',
        'energia' => 'luz kwh contador',
        'inventory/spare-part/spare-parts' => 'materiales existencias stock',
        'despachos' => 'vale salida',
        'kardex' => 'movimientos entradas salidas',
        'production-calendar/production-calendars' => 'fruta procesada toneladas rff',
        'tanques-de-aceite' => 'cpo medidas',
        'inventario-palmiste' => 'pko almendra',
        'maquila' => 'pko',
        'attendance-days' => 'asistencia',
        'attendance-scans' => 'entradas salidas carné qr',
        'porteria' => 'entradas salidas carné qr',
        'alimentacion' => 'comidas almuerzos',
        'payroll-runs' => 'pagos quincena sueldos',
        'employees' => 'trabajadores empleados carnés',
        'certificados' => 'certificación laboral carta retiro',
        'hallazgos-sst' => 'seguridad ambiental',
        'dashboard' => 'kpi indicadores',
        'audit/audit-logs' => 'auditoría',
    ];

    /** Con estas o menos el menú va todo abierto: plegarlo solo agregaría un clic. */
    private const int FIT_OPEN = 12;

    /** @return list<NavigationGroup> */
    public static function groups(): array
    {
        $groups = [];

        foreach (self::SECTIONS as $modules) {
            foreach ($modules as $module => $icon) {
                $groups[] = NavigationGroup::make($module)->icon($icon);
            }
        }

        return $groups;
    }

    /** @return list<string> */
    public static function modulesOf(string $section): array
    {
        return array_keys(self::SECTIONS[$section]);
    }

    /**
     * @return array{loose: list<Option>, sections: array<string, list<Module>>, favorites: list<Option>, short: bool}
     */
    public static function build(): array
    {
        $loose = [];
        $modules = [];
        $total = 0;

        foreach (Filament::getNavigation() as $group) {
            $label = self::text($group->getLabel());
            $options = [];

            foreach ($group->getItems() as $item) {
                $options[] = self::option($item, $label);
            }

            $total += count($options);

            if ($label === '') {
                $loose = $options;

                continue;
            }

            $modules[$label] = [
                'label' => $label,
                'icon' => $group->getIcon(),
                'options' => $options,
                'direct' => count($options) === 1,
                'active' => in_array(true, array_column($options, 'active'), true),
                'open' => false,
                'count' => array_sum(array_map(fn (array $option): int => (int) preg_replace('/\D/', '', (string) $option['badge']), $options)),
                'color' => in_array('danger', array_column($options, 'color'), true) ? 'danger' : 'warning',
            ];
        }

        // Suelto, el buscador igual lo encuentra por el nombre de su módulo.
        foreach ($modules as $name => $module) {
            if ($module['direct']) {
                $modules[$name]['options'][0]['keywords'] .= ' '.$name;
            }
        }

        $short = $total <= self::FIT_OPEN;
        $alone = count($modules) === 1;
        $sections = [];

        foreach (self::SECTIONS as $section => $names) {
            foreach (array_keys($names) as $name) {
                if (isset($modules[$name])) {
                    $sections[$section][] = [...$modules[$name], 'open' => $short || $alone || $modules[$name]['active']];
                }
            }
        }

        return [
            'loose' => $loose,
            'sections' => $sections,
            'favorites' => self::favorites($modules),
            'short' => $short,
        ];
    }

    /**
     * Marca o desmarca una pantalla. Solo entra la que la persona tiene en su menú.
     */
    public static function toggleFavorite(string $screen): void
    {
        $tenantId = Filament::getTenant()?->getKey();
        $userId = auth()->id();

        if ($tenantId === null || $userId === null) {
            return;
        }

        if (MenuFavorite::query()->forTenant($tenantId)->where('user_id', $userId)->where('screen', $screen)->delete() > 0) {
            return;
        }

        $screens = collect(self::build()['sections'])->flatten(1)->reject(fn (array $module): bool => $module['direct'])
            ->flatMap(fn (array $module): array => array_column($module['options'], 'key'));

        if ($screens->contains($screen)) {
            MenuFavorite::query()->createOrFirst(['tenant_id' => $tenantId, 'user_id' => $userId, 'screen' => $screen]);
        }
    }

    /**
     * Las favoritas en el orden en que se marcaron. Si a la persona le quitaron el permiso, la
     * pantalla deja de salir aunque siga marcada; si se lo devuelven, vuelve.
     *
     * @param  array<string, Module>  $modules
     * @return list<Option>
     */
    private static function favorites(array $modules): array
    {
        $tenantId = Filament::getTenant()?->getKey();

        if ($tenantId === null || auth()->guest()) {
            return [];
        }

        $options = collect($modules)->reject(fn (array $module): bool => $module['direct'])->pluck('options')->flatten(1)->keyBy('key');

        return MenuFavorite::query()->forTenant($tenantId)->where('user_id', auth()->id())
            ->orderBy('created_at')->orderBy('id')->pluck('screen')
            ->map(fn (string $screen): ?array => $options->get($screen))
            ->filter()->values()->all();
    }

    /** @return Option */
    private static function option(NavigationItem $item, string $module): array
    {
        $badge = $item->getBadge();
        $color = $item->getBadgeColor($badge);
        $url = (string) $item->getUrl();
        $key = self::key($url);

        return [
            'key' => $key,
            'label' => self::text($item->getLabel()),
            'url' => $url,
            'icon' => $item->getIcon(),
            'badge' => filled($badge) ? (string) $badge : null,
            'color' => is_string($color) ? $color : null,
            'active' => $item->isActive(),
            'new_tab' => $item->shouldOpenUrlInNewTab(),
            'stage' => self::STAGES[$module][intdiv($item->getSort(), 10)] ?? null,
            'keywords' => self::KEYWORDS[$key] ?? '',
        ];
    }

    /** La dirección sin el sitio ni la empresa: «work-orders», «alerts?tab=sst». */
    private static function key(string $url): string
    {
        $slug = Filament::getTenant()?->getAttribute('slug');
        $path = (string) parse_url($url, PHP_URL_PATH).'/';
        $query = parse_url($url, PHP_URL_QUERY);

        return trim($slug === null ? $path : Str::after($path, "/{$slug}/"), '/').($query ? "?{$query}" : '');
    }

    private static function text(string|Htmlable|null $label): string
    {
        return $label instanceof Htmlable ? trim(strip_tags($label->toHtml())) : (string) $label;
    }
}
