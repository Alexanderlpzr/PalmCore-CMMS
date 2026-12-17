<?php

use App\Filament\Pages\ConsumoDeEnergia;
use App\Filament\Pages\GastosDeMantenimiento;
use App\Filament\Pages\Inicio;
use App\Filament\Pages\Presupuesto;
use App\Filament\Pages\ProductividadYEficiencia;
use App\Filament\Pages\ResumenEjecutivo;
use App\Filament\Pages\TableroTalentoHumano;
use App\Filament\Resources\PayrollConcepts\PayrollConceptResource;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * Mantenimiento y talento humano, cada uno en lo suyo.
 *
 * La cuenta de RRHH ve Personal, horas y nómina, y nada de la planta. El administrador
 * del tenant ve la planta y nada de la nómina. Se prueba recorriendo todas las pantallas
 * del panel y no una lista escrita a mano: el fallo que esto vino a cerrar fueron siete
 * pantallas de indicadores que no preguntaban nada, y una pantalla nueva que olvide
 * preguntar tiene que romper este test.
 */

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);

    $this->tenant = Tenant::factory()->create();
    app(TenantRolesSeeder::class)->run($this->tenant);
    setPermissionsTeamId($this->tenant->id);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function actingWithTenantRole(string $role, Tenant $tenant): User
{
    $user = User::factory()->create(['is_active' => true, 'is_super_admin' => false]);
    $user->tenants()->attach($tenant->id, ['joined_at' => now()]);

    setPermissionsTeamId($tenant->id);
    $user->assignRole($role);
    $user = $user->fresh();

    test()->actingAs($user);
    Filament::setTenant($tenant);

    return $user;
}

/**
 * Los grupos de menú de cada pantalla a la que el usuario actual puede entrar.
 *
 * @return list<string>
 */
function accessibleNavigationGroups(): array
{
    $panel = Filament::getPanel('admin');
    $groups = [];

    foreach ([...$panel->getResources(), ...$panel->getPages()] as $screen) {
        if ($screen::canAccess()) {
            $groups[] = (string) ($screen::getNavigationGroup() ?? 'Sin grupo').' / '.class_basename($screen);
        }
    }

    return $groups;
}

it('talento humano solo entra a las pantallas de Talento Humano', function (): void {
    actingWithTenantRole('talento-humano', $this->tenant);

    $outside = array_values(array_filter(
        accessibleNavigationGroups(),
        // Inicio es la raíz del panel y tiene que dejar entrar para redirigir a Personal.
        // Notificaciones es la bandeja propia de cada persona: solo muestra sus avisos.
        fn (string $screen): bool => ! str_starts_with($screen, 'Talento Humano')
            && ! in_array($screen, ['Sin grupo / Inicio', 'Sin grupo / Notificaciones'], true),
    ));

    expect($outside)->toBe([]);
});

it('talento humano sí entra a sus once pantallas', function (): void {
    actingWithTenantRole('talento-humano', $this->tenant);

    $hr = array_filter(accessibleNavigationGroups(), fn (string $screen): bool => str_starts_with($screen, 'Talento Humano'));

    // La séptima, desde 2026-10: «Marcas de portería», el historial de la puerta. La
    // octava, el indicador «Factor de horas»; la novena, «Horas extras»; la décima, «Alimentación»; la undécima, «Horas confirmadas».
    // La duodécima, el «Tablero» con el que abre el panel.
    // La decimotercera, «Revisar semana»: la cuadrícula para confirmar rápido.
    // La decimocuarta, «Costo de personal»: el costo del día y del corte en tortas.
    // La decimoquinta, «Certificados»: la certificación laboral y los documentos del egreso.
    expect($hr)->toHaveCount(15)
        ->and($hr)->toContain('Talento Humano · Personal y ajustes / Certificados')
        ->and($hr)->toContain('Talento Humano · Día a día / CostoDePersonal')
        ->and($hr)->toContain('Talento Humano · Día a día / RevisarHoras')
        ->and($hr)->toContain('Talento Humano · Día a día / TableroTalentoHumano')
        ->and($hr)->toContain('Talento Humano · Día a día / AttendanceScanResource')
        ->and($hr)->toContain('Talento Humano · Cierre del corte / FactorDeHoras')
        ->and($hr)->toContain('Talento Humano · Cierre del corte / HorasExtras')
        ->and($hr)->toContain('Talento Humano · Cierre del corte / Alimentacion')
        ->and($hr)->toContain('Talento Humano · Día a día / HorasConfirmadas');
});

it('el administrador no entra a ninguna pantalla de Talento Humano', function (): void {
    actingWithTenantRole('administrador-general', $this->tenant);

    $hr = array_filter(accessibleNavigationGroups(), fn (string $screen): bool => str_starts_with($screen, 'Talento Humano'));

    expect($hr)->toBe([]);
});

it('el administrador sigue entrando a lo de mantenimiento', function (): void {
    actingWithTenantRole('administrador-general', $this->tenant);

    expect(accessibleNavigationGroups())
        ->toContain('Gestión de Activos / EquipmentResource')
        ->toContain('Indicadores / Dashboard');
});

it('mantenimiento ve los indicadores de la planta en el menú', function (): void {
    actingWithTenantRole('mantenimiento', $this->tenant);

    expect(Presupuesto::shouldRegisterNavigation())->toBeTrue()
        ->and(GastosDeMantenimiento::shouldRegisterNavigation())->toBeTrue()
        ->and(ResumenEjecutivo::shouldRegisterNavigation())->toBeTrue()
        ->and(ProductividadYEficiencia::shouldRegisterNavigation())->toBeTrue()
        ->and(ConsumoDeEnergia::shouldRegisterNavigation())->toBeTrue();
});

it('talento humano no ve en el menú los indicadores de la planta', function (): void {
    actingWithTenantRole('talento-humano', $this->tenant);

    expect(Presupuesto::shouldRegisterNavigation())->toBeFalse()
        ->and(GastosDeMantenimiento::shouldRegisterNavigation())->toBeFalse()
        ->and(ResumenEjecutivo::shouldRegisterNavigation())->toBeFalse()
        ->and(ProductividadYEficiencia::shouldRegisterNavigation())->toBeFalse()
        ->and(ConsumoDeEnergia::shouldRegisterNavigation())->toBeFalse();
});

it('el administrador no puede asignarse el rol de talento humano', function (): void {
    // La separación sería de escaparate si el administrador pudiera darse el rol. No
    // puede porque Usuarios y Roles son pantallas solo del superadministrador.
    actingWithTenantRole('administrador-general', $this->tenant);

    expect(UserResource::canAccess())->toBeFalse()
        ->and(RoleResource::canAccess())->toBeFalse();
});

it('talento humano aterriza en su tablero y no en el portal de mantenimiento', function (): void {
    actingWithTenantRole('talento-humano', $this->tenant);

    Livewire::test(Inicio::class)->assertRedirect(TableroTalentoHumano::getUrl());

    expect(Inicio::shouldRegisterNavigation())->toBeFalse();
});

it('no muestra «Conceptos de nómina» en el menú mientras la liquidación no la use', function (): void {
    expect(PayrollConceptResource::shouldRegisterNavigation())->toBeFalse();
});
