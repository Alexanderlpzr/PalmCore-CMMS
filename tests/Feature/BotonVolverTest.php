<?php

use App\Filament\Pages\CuadroCruce;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Inicio;
use App\Filament\Pages\Porteria;
use App\Filament\Pages\TableroAlmacen;
use App\Filament\Pages\TableroDireccion;
use App\Filament\Pages\TableroSst;
use App\Filament\Pages\TableroTalentoHumano;
use App\Filament\Platform\Pages\PlatformDashboard;
use App\Filament\Resources\Areas\Pages\EditArea;
use App\Filament\Resources\Commercial\SalesDispatch\Pages\ListSalesDispatches;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\Equipment\Pages\CreateEquipment;
use App\Filament\Resources\Equipment\Pages\EditEquipment;
use App\Filament\Resources\Equipment\Pages\ViewEquipment;
use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\Area;
use App\Models\Equipment;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Filament\Pages\SimplePage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * «Volver» en todas las pantallas (pedido 2026-12-11): unas lo tenían y otras no. Las
 * pruebas recorren el panel y no una lista escrita a mano, para que una pantalla nueva no
 * pueda quedarse sin él.
 */

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::factory()->create();
    app(TenantRolesSeeder::class)->run($this->tenant);
    setPermissionsTeamId($this->tenant->id);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    CurrentTenant::set($this->tenant);

    $this->entrar = function (string $rol): User {
        $user = User::factory()->create(['is_active' => true, 'is_super_admin' => false]);
        $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $user->assignRole($rol);
        $user = $user->fresh();
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->tenant);

        return $user;
    };
});

/** @return array{usuario: string, titulo: string, destino: string, destinoTitulo: string, portada: bool, formulario: bool}|null */
function botonVolver(string|TestResponse $html): ?array
{
    $html = is_string($html) ? $html : $html->getContent();

    return preg_match('/data-volver="([^"]*)"/', $html, $match) === 1
        ? json_decode(html_entity_decode($match[1], ENT_QUOTES), true)
        : null;
}

it('pone el botón en todas las pantallas que cada rol puede abrir', function (string $rol, string $portada): void {
    ($this->entrar)($rol);
    $panel = Filament::getPanel('admin');
    $sinBoton = [];
    $conBoton = 0;

    $urls = collect($panel->getPages())
        ->filter(fn (string $page): bool => $page !== Inicio::class && ! is_subclass_of($page, SimplePage::class) && $page::canAccess())
        ->mapWithKeys(fn (string $page): array => [$page => $page::getUrl()]);

    foreach ($panel->getResources() as $resource) {
        if ($resource::canAccess()) {
            $urls[$resource::getPages()['index']->getPage()] = $resource::getUrl('index');
        }

        if ($resource::hasPage('create') && $resource::canAccess() && $resource::canCreate()) {
            $urls[$resource::getPages()['create']->getPage()] = $resource::getUrl('create');
        }
    }

    foreach ($urls as $page => $url) {
        $respuesta = $this->get($url);

        // Las que solo llevan a otra («Indicadores de paros» es una pestaña del Dashboard).
        if ($respuesta->isRedirect()) {
            continue;
        }

        $boton = $respuesta->isOk() ? botonVolver($respuesta) : null;

        // La portada de cada quien es el comienzo: es la única que no lleva a otra parte.
        if ($boton === null || $boton['portada'] !== ($page === $portada)) {
            $sinBoton[] = class_basename($page).' ('.$respuesta->getStatusCode().')';
        } elseif (! $boton['portada']) {
            $conBoton++;
        }
    }

    expect($sinBoton)->toBe([])
        ->and($conBoton)->toBeGreaterThan(0);
})->with([
    'administrador' => ['administrador-general', Inicio::class],
    'mantenimiento' => ['mantenimiento', Inicio::class],
    'talento humano' => ['talento-humano', TableroTalentoHumano::class],
    'almacén' => ['almacen', TableroAlmacen::class],
    'SST' => ['sst', TableroSst::class],
    'ambiental' => ['ambiental', TableroSst::class],
    'producción' => ['produccion', TableroSst::class],
    'dirección administrativa' => ['direccion-administrativa', CuadroCruce::class],
    'auxiliar' => ['auxiliar-direccion-administrativa', ListSalesDispatches::class],
    'gerencia' => ['gerencia-general', TableroDireccion::class],
    'dirección de producción' => ['direccion-produccion', Dashboard::class],
]);

it('lo pone también en el panel de plataforma', function (): void {
    $this->actingAs(User::factory()->create(['is_active' => true, 'is_super_admin' => true])->fresh());
    $panel = Filament::getPanel('platform');
    Filament::setCurrentPanel($panel);

    $pages = collect($panel->getPages());

    foreach ($panel->getResources() as $resource) {
        foreach (['index', 'create'] as $name) {
            $pages->push(($resource::getPages()[$name] ?? null)?->getPage());
        }
    }

    $sinBoton = $pages->filter()->reject(
        fn (string $page): bool => (botonVolver(Livewire::test($page)->html())['portada'] ?? null) === ($page === PlatformDashboard::class),
    );

    expect($sinBoton->values()->all())->toBe([]);
});

it('no le pone botón al vigilante, que solo tiene la portería', function (): void {
    ($this->entrar)('porteria');

    expect(Inicio::landingPage())->toBe(Porteria::class)
        ->and(botonVolver($this->get(Porteria::getUrl())->assertOk()))->portada->toBeTrue();
});

it('lleva de la ficha a su listado cuando se llegó por un enlace directo', function (): void {
    ($this->entrar)('administrador-general');
    $equipment = Equipment::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Prensa 1']);

    $ficha = botonVolver(Livewire::test(ViewEquipment::class, ['record' => $equipment->getKey()])->html());

    expect($ficha)
        ->destino->toBe(EquipmentResource::getUrl('index'))
        ->destinoTitulo->toBe(EquipmentResource::getNavigationLabel())
        ->titulo->toContain('Prensa 1')
        ->formulario->toBeFalse();
});

it('no cuenta como pantalla anterior el formulario por el que solo se pasó', function (): void {
    ($this->entrar)('administrador-general');
    $equipment = Equipment::factory()->create(['tenant_id' => $this->tenant->id]);
    $area = Area::factory()->create(['tenant_id' => $this->tenant->id]);

    expect(botonVolver(Livewire::test(CreateEquipment::class)->html()))->formulario->toBeTrue()
        ->and(botonVolver(Livewire::test(EditEquipment::class, ['record' => $equipment->getKey()])->html()))->formulario->toBeTrue()
        // Las secciones no tienen ficha aparte: la de editar es a la que se vuelve.
        ->and(botonVolver(Livewire::test(EditArea::class, ['record' => $area->getKey()])->html()))->formulario->toBeFalse();
});

it('da salida en español desde una pantalla sin permiso o que no existe', function (): void {
    ($this->entrar)('almacen');

    $this->get(CuadroCruce::getUrl())
        ->assertForbidden()
        ->assertSee('No tiene acceso a esta pantalla')
        ->assertSee('Volver')
        ->assertSee('Ir al inicio');

    $this->get('/una-pagina-que-no-existe')
        ->assertNotFound()
        ->assertSee('No encontramos esta página')
        ->assertDontSee('could not be found');
});

it('muestra el motivo propio del sistema y no el mensaje interno', function (): void {
    expect(view('errors.403', ['exception' => new RuntimeException('Esta OT no puede editarse en su estado actual.')])->render())
        ->toContain('Esta OT no puede editarse en su estado actual.')
        ->and(view('errors.404', ['exception' => new RuntimeException('No query results for model [App\Models\WorkOrder] 5')])->render())
        ->not->toContain('App\Models');
});
