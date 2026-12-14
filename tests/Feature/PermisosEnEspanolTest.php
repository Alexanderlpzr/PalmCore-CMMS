<?php

use App\Filament\Resources\Permissions\Pages\ListPermissions;
use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\PermissionCatalog;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Quien arma un rol lee «Cerrar órdenes de trabajo», no «work-orders.close» (2026-12-12). El
 * nombre es solo para leer: guardar tiene que dejar exactamente los mismos permisos.
 */

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);

    $this->tenant = Tenant::factory()->create();
    app(TenantRolesSeeder::class)->run($this->tenant);

    $this->actingAs(User::factory()->create(['is_super_admin' => true, 'is_active' => true]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->tenant);
    setPermissionsTeamId($this->tenant->id);

    $this->permisosDe = fn (string $rol): array => Role::query()
        ->where('team_id', $this->tenant->id)->where('name', $rol)->sole()
        ->permissions()->pluck('name')->sort()->values()->all();
});

it('tiene nombre en español para cada permiso, sin repetir ninguno', function (): void {
    $catalogo = PermissionCatalog::labels();

    expect(array_keys($catalogo))->toEqualCanonicalizing(Permission::query()->pluck('name')->all())
        ->and(array_sum(array_map(count(...), PermissionCatalog::areas())))->toBe(count($catalogo))
        ->and(collect($catalogo)->duplicates()->all())->toBe([]);
});

it('guardar un rol sin tocar nada deja sus permisos como estaban', function (string $rol): void {
    $antes = ($this->permisosDe)($rol);
    $role = Role::query()->where('team_id', $this->tenant->id)->where('name', $rol)->sole();

    Livewire::test(EditRole::class, ['record' => $role->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($antes)->not->toBe([])->and(($this->permisosDe)($rol))->toBe($antes);
})->with(['administrador-general', 'direccion-administrativa', 'talento-humano']);

it('quita y agrega en un área sin tocar las demás', function (): void {
    $antes = ($this->permisosDe)('almacen');
    $role = Role::query()->where('team_id', $this->tenant->id)->where('name', 'almacen')->sole();
    $id = fn (string $permiso): string => Permission::query()->where('name', $permiso)->sole()->id;

    Livewire::test(EditRole::class, ['record' => $role->getRouteKey()])
        ->assertSee('Editar Almacén')
        ->assertSee('Registrar entradas al almacén')
        ->assertDontSee('inventory.entry')
        ->fillForm(['permissions_inventario' => [$id('inventory.view'), $id('spare-parts.delete')]])
        ->call('save')
        ->assertHasNoFormErrors();

    $deOtrasAreas = array_filter($antes, fn (string $permiso): bool => PermissionCatalog::area($permiso) !== 'Inventario');

    expect($deOtrasAreas)->not->toBe([])
        ->and(($this->permisosDe)('almacen'))
        ->toEqualCanonicalizing([...$deOtrasAreas, 'inventory.view', 'spare-parts.delete']);
});

it('lo marcado al crear un rol es lo que el usuario puede hacer', function (): void {
    $id = fn (string $permiso): string => Permission::query()->where('name', $permiso)->sole()->id;

    Livewire::test(CreateRole::class)
        ->fillForm([
            'name' => 'comunicaciones',
            'permissions_portal_de_inicio' => [$id('announcements.create')],
            'permissions_mantenimiento' => [$id('work-orders.view')],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::factory()->create(['is_super_admin' => false, 'is_active' => true]);
    $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
    $user->assignRole('comunicaciones');
    $user = $user->fresh();

    expect($user->hasPermissionTo('announcements.create'))->toBeTrue()
        ->and($user->hasPermissionTo('work-orders.view'))->toBeTrue()
        ->and($user->hasPermissionTo('announcements.delete'))->toBeFalse();
});

it('muestra un permiso que esté en la base y no en el catálogo', function (): void {
    Permission::create(['name' => 'antiguo.permiso', 'guard_name' => 'web']);

    Livewire::test(CreateRole::class)->assertSee('antiguo.permiso');
});

it('encuentra los permisos por su nombre en español, con o sin tilde', function (): void {
    $cerrar = Permission::query()->where('name', 'work-orders.close')->sole();
    $anuncio = Permission::query()->where('name', 'announcements.create')->sole();

    Livewire::test(ListPermissions::class)
        ->searchTable('cerrar ordenes')
        ->assertCanSeeTableRecords([$cerrar])
        ->assertCanNotSeeTableRecords([$anuncio])
        ->searchTable('announcements.create')
        ->assertCanSeeTableRecords([$anuncio])
        ->searchTable('')
        ->filterTable('area', 'Mantenimiento')
        ->assertCanNotSeeTableRecords([$anuncio]);
});

it('muestra los roles por su nombre', function (): void {
    $almacen = Role::query()->where('team_id', $this->tenant->id)->where('name', 'almacen')->sole();

    Livewire::test(ListRoles::class)->assertTableColumnFormattedStateSet('name', 'Almacén', $almacen);
});
