<?php

use App\Models\Tenant;
use App\Models\User;
use App\Support\MenuSearch;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Spatie\Permission\PermissionRegistrar;

/*
 * El buscador, el botón de plegar y los iconos del menú lateral (2026-12-14). Las opciones las
 * lee el navegador del propio menú; del servidor solo salen las palabras con que se buscan.
 */

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::factory()->create();
    app(TenantRolesSeeder::class)->run($this->tenant);

    $this->entrar = function (?string $rol): void {
        $user = User::factory()->create(['is_active' => true, 'is_super_admin' => $rol === null]);
        $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        setPermissionsTeamId($this->tenant->id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if ($rol !== null) {
            $user->assignRole($rol);
        }

        $this->actingAs($user->fresh());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->tenant);
    };
});

it('pone el buscador y el botón de plegar en el menú de cualquier rol', function (string $rol): void {
    ($this->entrar)($rol);

    $this->get(route('filament.admin.pages.notificaciones', ['tenant' => $this->tenant]))
        ->assertOk()
        ->assertSee('placeholder="Buscar en el menú"', false)
        ->assertSee('class="fronda-plegar"', false);
})->with(['almacen', 'mantenimiento', 'porteria']);

it('solo da las palabras de las pantallas que la persona tiene en su menú', function (): void {
    ($this->entrar)('almacen');

    expect(MenuSearch::keywords())
        ->toHaveKey('Kardex')
        ->not->toHaveKeys(['Nóminas', 'Personal']);
});

it('tiene cada palabra puesta a una opción que sí está en el menú', function (): void {
    ($this->entrar)(null);

    $opciones = collect(Filament::getCurrentPanel()->getNavigation())
        ->flatMap(fn (NavigationGroup $grupo) => collect($grupo->getItems())->map(fn (NavigationItem $opcion): string => $opcion->getLabel()));

    expect(MenuSearch::keywords())->toHaveCount(24)
        ->and(collect(MenuSearch::keywords())->keys()->diff($opciones)->values()->all())->toBe([]);
});

it('da a cada opción un icono que no se repite dentro de su módulo', function (): void {
    ($this->entrar)(null);

    foreach (Filament::getCurrentPanel()->getNavigation() as $grupo) {
        $iconos = collect($grupo->getItems())->mapWithKeys(fn (NavigationItem $opcion): array => [$opcion->getLabel() => $opcion->getIcon()]);

        expect($iconos->filter(fn ($icono): bool => blank($icono))->keys()->all())->toBe([], "Sin icono en «{$grupo->getLabel()}»")
            ->and($iconos->duplicates()->keys()->all())->toBe([], "Icono repetido en «{$grupo->getLabel()}»");
    }
});

it('pinta el icono de cada opción aunque su módulo tenga el suyo', function (): void {
    // Filament lo quita y deja un punto: se conserva en la copia de su vista
    // (resources/views/vendor/filament-panels/components/sidebar/group.blade.php).
    ($this->entrar)('almacen');

    $html = $this->get(route('filament.admin.pages.notificaciones', ['tenant' => $this->tenant]))->assertOk()->getContent();

    expect($html)->toContain('fi-sidebar-item-icon')
        ->not->toContain('fi-sidebar-item-grouped-border');
});
