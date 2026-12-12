<?php

use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\IndexedPermissionRegistrar;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\PermissionRegistrar;

/*
 * El índice de permisos por nombre: contesta lo mismo que la librería, sin recorrer los
 * 155 permisos en cada pregunta, y se entera cuando un permiso o un rol cambia.
 */

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    CurrentTenant::set($this->tenant);
    setPermissionsTeamId($this->tenant->id);

    foreach (['cosas.view', 'cosas.manage'] as $name) {
        Permission::findOrCreate($name, 'web');
    }

    $this->role = Role::create(['name' => 'bodega', 'guard_name' => 'web', 'team_id' => $this->tenant->id]);
    $this->role->givePermissionTo('cosas.view');
    $this->user = User::factory()->create(['is_active' => true, 'is_super_admin' => false]);
    $this->user->assignRole($this->role);
});

it('answers permissions from the indexed registrar', function (): void {
    expect(app(PermissionRegistrar::class))->toBeInstanceOf(IndexedPermissionRegistrar::class)
        ->and($this->user->can('cosas.view'))->toBeTrue()
        ->and($this->user->can('cosas.manage'))->toBeFalse()
        ->and($this->user->checkPermissionTo('no.existe'))->toBeFalse()
        ->and(fn () => $this->user->hasPermissionTo('no.existe'))->toThrow(PermissionDoesNotExist::class);
});

it('notices a permission granted, revoked, created or renamed after the first answer', function (): void {
    expect($this->user->can('cosas.manage'))->toBeFalse();

    $this->role->givePermissionTo('cosas.manage');
    expect($this->user->fresh()->can('cosas.manage'))->toBeTrue();

    $this->role->revokePermissionTo('cosas.manage');
    expect($this->user->fresh()->can('cosas.manage'))->toBeFalse();

    $this->role->givePermissionTo(Permission::create(['name' => 'cosas.nuevas', 'guard_name' => 'web']));
    expect($this->user->fresh()->can('cosas.nuevas'))->toBeTrue();

    Permission::findByName('cosas.nuevas', 'web')->update(['name' => 'cosas.viejas']);
    expect($this->user->fresh()->checkPermissionTo('cosas.nuevas'))->toBeFalse()
        ->and($this->user->fresh()->can('cosas.viejas'))->toBeTrue();
});

it('does not answer for another guard', function (): void {
    Permission::findOrCreate('cosas.api', 'api');

    expect(fn () => Permission::findByName('cosas.api', 'web'))->toThrow(PermissionDoesNotExist::class)
        ->and(Permission::findByName('cosas.api', 'api')->name)->toBe('cosas.api');
});

it('asks the database nothing once the permissions are loaded', function (): void {
    $this->user->can('cosas.view');
    DB::enableQueryLog();

    foreach (range(1, 20) as $i) {
        $this->user->can('cosas.view');
        $this->user->can('cosas.manage');
    }

    expect(DB::getQueryLog())->toBeEmpty();
});
