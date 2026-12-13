<?php

use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Inventory\Warehouse\WarehouseResource;
use App\Livewire\MenuLateral;
use App\Models\AttendanceDay;
use App\Models\MenuFavorite;
use App\Models\Tenant;
use App\Models\User;
use App\Support\MainMenu;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::factory()->create();

    $this->entrar = function (?string $rol, ?Tenant $empresa = null): User {
        $empresa ??= $this->tenant;
        app(TenantRolesSeeder::class)->run($empresa);

        $user = User::factory()->create(['is_active' => true, 'is_super_admin' => $rol === null]);
        $user->tenants()->attach($empresa->id, ['joined_at' => now()]);
        setPermissionsTeamId($empresa->id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if ($rol !== null) {
            $user->assignRole($rol);
        }

        $this->actingAs($user = $user->fresh());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($empresa);

        return $user;
    };

    $this->favoritas = fn (): array => array_column(MainMenu::build()['favorites'], 'label');
});

it('guarda las favoritas de cada persona y las quita con el segundo toque', function (): void {
    ($this->entrar)('almacen');

    Livewire::test(MenuLateral::class)
        ->call('alternarFavorito', 'kardex')
        ->call('alternarFavorito', 'conteos')
        ->assertOk();

    expect(($this->favoritas)())->toBe(['Kardex', 'Conteos']);

    Livewire::test(MenuLateral::class)->call('alternarFavorito', 'kardex');
    expect(($this->favoritas)())->toBe(['Conteos']);

    // Otra persona de la misma empresa empieza sin ninguna.
    ($this->entrar)('almacen');
    expect(($this->favoritas)())->toBe([]);
});

it('separa las favoritas por empresa', function (): void {
    $user = ($this->entrar)(null);
    Livewire::test(MenuLateral::class)->call('alternarFavorito', 'kardex');

    Filament::setTenant(Tenant::factory()->create());

    expect(MenuFavorite::query()->acrossAllTenants()->where('user_id', $user->id)->count())->toBe(1)
        ->and(($this->favoritas)())->toBe([]);
});

it('no guarda una pantalla que la persona no tiene en su menú', function (string $pantalla): void {
    ($this->entrar)('almacen');

    Livewire::test(MenuLateral::class)->call('alternarFavorito', $pantalla);

    expect(MenuFavorite::query()->acrossAllTenants()->exists())->toBeFalse();
})->with(['payroll-runs', 'no-existe']);

it('deja de mostrar una favorita cuando a la persona le quitan el permiso', function (): void {
    $user = ($this->entrar)('almacen');
    MenuFavorite::query()->create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'screen' => 'payroll-runs']);

    expect(($this->favoritas)())->toBe([]);
});

it('abre directo el módulo del que la persona ve una sola pantalla', function (): void {
    ($this->entrar)('mantenimiento');

    $modulos = collect(MainMenu::build()['sections']['Trabajo diario'])->keyBy('label');

    // Con el nombre de la pantalla a la que va, y el buscador la encuentra por el del módulo.
    expect($modulos['Producción']['direct'])->toBeTrue()
        ->and($modulos['Producción']['options'][0]['label'])->toBe('Producción diaria')
        ->and($modulos['Producción']['options'][0]['keywords'])->toContain('Producción')
        ->and($modulos['Mantenimiento']['direct'])->toBeFalse();
});

/** @return list<string> Los módulos que la página trae abiertos */
function modulosAbiertos(string $html): array
{
    return collect(explode('data-modulo="', $html))->skip(1)
        ->mapWithKeys(fn (string $trozo): array => [strstr($trozo, '"', true) => ! str_contains(strstr($trozo, '>', true), 'fi-collapsed')])
        ->filter()->keys()->all();
}

it('abre solo el módulo de la pantalla en uso', function (): void {
    ($this->entrar)('direccion-administrativa');

    $html = $this->get(EmployeeResource::getUrl('index'))->assertOk()
        ->assertSeeInOrder(['Buscar en el menú', 'Favoritos', 'Trabajo diario', 'Día a día', 'Cierre del corte', 'Personal y ajustes'])
        ->assertDontSee('Configuración')
        ->getContent();

    expect(modulosAbiertos($html))->toBe(['Talento Humano']);
});

it('deja todo abierto a quien tiene pocas pantallas', function (): void {
    ($this->entrar)('almacen');

    expect(modulosAbiertos($this->get(WarehouseResource::getUrl('index'))->assertOk()->getContent()))
        ->toBe(['Inventario', 'Equipos y planta']);
});

it('suma en el módulo lo pendiente de sus pantallas', function (): void {
    ($this->entrar)('talento-humano');
    AttendanceDay::factory()->count(3)->create(['tenant_id' => $this->tenant->id]);

    $modulo = collect(MainMenu::build()['sections']['Trabajo diario'])->firstWhere('label', 'Talento Humano');

    expect($modulo['count'])->toBe(3)
        ->and(collect($modulo['options'])->firstWhere('key', 'attendance-days')['badge'])->toBe('3');
});

it('tiene palabras de búsqueda solo para pantallas que existen', function (): void {
    ($this->entrar)(null);
    $menu = MainMenu::build();
    $claves = collect($menu['sections'])->flatten(1)->pluck('options')->flatten(1)->concat($menu['loose'])->pluck('key');

    expect(array_diff(array_keys((new ReflectionClassConstant(MainMenu::class, 'KEYWORDS'))->getValue()), $claves->all()))->toBe([]);
});
