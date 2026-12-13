<?php

use App\Domain\Shared\Enums\SubscriptionStatus;
use App\Filament\Pages\DataAudit;
use App\Filament\Platform\Pages\PlatformDashboard;
use App\Filament\Resources\Audit\AuditLogResource;
use App\Filament\Resources\Audit\Pages\ListAuditLogs;
use App\Filament\Resources\Automation\AutomationRule\AutomationRuleResource;
use App\Filament\Resources\Permissions\PermissionResource;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * El superadministrador escoge una extractora, entra y sigue siendo superadministrador:
 * ve los módulos de todos los usuarios de esa empresa, y solo los datos de esa empresa
 * (pedido 2026-12-12). Las pruebas recorren el panel y no una lista escrita a mano, para
 * que una pantalla nueva que se olvide de él rompa aquí.
 */

const ROLES_DE_EMPRESA = [
    'administrador-general', 'mantenimiento', 'almacen', 'sst', 'ambiental', 'produccion', 'direccion-produccion',
    'direccion-administrativa', 'auxiliar-direccion-administrativa', 'gerencia-general', 'talento-humano', 'porteria',
];

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);

    $this->pajuil = Tenant::factory()->create(['name' => 'Extractora El Pajuil', 'slug' => 'pajuil']);
    $this->otra = Tenant::factory()->create(['name' => 'Otra Extractora', 'slug' => 'otra']);
    app(TenantRolesSeeder::class)->run($this->pajuil);
    app(TenantRolesSeeder::class)->run($this->otra);

    $this->superAdmin = User::factory()->create(['is_super_admin' => true, 'is_active' => true]);
    // Con su doble factor ya puesto: sin él, EnforceTwoFactor lo manda a configurarlo.
    $this->superAdmin->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $this->superAdmin = $this->superAdmin->fresh();

    $this->personaDe = function (Tenant $tenant, string $rol): User {
        $user = User::factory()->create(['is_super_admin' => false, 'is_active' => true]);
        $user->tenants()->attach($tenant->id, ['joined_at' => now()]);
        setPermissionsTeamId($tenant->id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->assignRole($rol);

        return $user->fresh();
    };

    $this->entrarA = function (Tenant $tenant, User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($tenant);
        setPermissionsTeamId($tenant->id);
    };

    $this->pantallas = function (): array {
        $panel = Filament::getPanel('admin');

        return array_values([...$panel->getResources(), ...$panel->getPages()]);
    };
});

// ── Escoger la extractora y entrar ───────────────────────────────────────────

it('ofrece en el inicio de la plataforma entrar a cada extractora, menos a las archivadas', function (): void {
    $archivada = Tenant::factory()->create(['name' => 'Extractora Archivada', 'slug' => 'archivada']);
    $archivada->delete();
    $this->otra->update(['subscription_status' => SubscriptionStatus::Suspended]);

    $this->actingAs($this->superAdmin);
    Filament::setCurrentPanel(Filament::getPanel('platform'));

    Livewire::test(PlatformDashboard::class)
        ->assertSeeInOrder(['Entrar a una extractora', 'Extractora El Pajuil', 'Otra Extractora', 'Suspendido', 'Salud del sistema'])
        ->assertSeeHtml('aria-label="Entrar a Extractora El Pajuil"')
        ->assertSeeHtml('href="'.url('/admin/pajuil').'"')
        ->assertSeeHtml('href="'.url('/admin/otra').'"')
        ->assertDontSeeHtml('href="'.url('/admin/archivada').'"');
});

it('entra a la extractora escogida sin dejar de ser superadministrador', function (): void {
    $this->actingAs($this->superAdmin)
        ->get('/admin/pajuil')
        ->assertOk()
        ->assertSee('Extractora El Pajuil')
        ->assertSee('Superadministrador');

    expect(auth()->user()->is($this->superAdmin))->toBeTrue();
});

it('no deja entrar a otra empresa a quien no es superadministrador', function (): void {
    $this->actingAs(($this->personaDe)($this->pajuil, 'administrador-general'))
        ->get('/admin/otra')
        ->assertNotFound();
});

// ── Todos los módulos ────────────────────────────────────────────────────────

it('abre al superadministrador todas las pantallas de la empresa', function (): void {
    ($this->entrarA)($this->pajuil, $this->superAdmin);

    $cerradas = array_filter(($this->pantallas)(), fn (string $pantalla): bool => ! $pantalla::canAccess());

    expect(array_values($cerradas))->toBe([]);
});

it('le muestra en el menú todo lo que ve en el suyo cada rol', function (string $rol): void {
    $menu = fn (): array => array_values(array_filter(
        ($this->pantallas)(),
        fn (string $pantalla): bool => $pantalla::canAccess() && $pantalla::shouldRegisterNavigation(),
    ));

    ($this->entrarA)($this->pajuil, ($this->personaDe)($this->pajuil, $rol));
    $delRol = $menu();

    ($this->entrarA)($this->pajuil, $this->superAdmin);

    expect($delRol)->not->toBe([])
        ->and(array_values(array_diff($delRol, $menu())))->toBe([]);
})->with(ROLES_DE_EMPRESA);

it('cubre todos los roles que se crean con la empresa', function (): void {
    // Un rol nuevo que no esté en la lista de arriba quedaría sin comprobar.
    expect(Role::where('team_id', $this->pajuil->id)->pluck('name')->all())
        ->toEqualCanonicalizing(ROLES_DE_EMPRESA);
});

it('ningún rol de empresa gana las pantallas de Fronda', function (string $rol): void {
    ($this->entrarA)($this->pajuil, ($this->personaDe)($this->pajuil, $rol));

    $abiertas = array_filter(
        [
            UserResource::class, RoleResource::class, PermissionResource::class, AuditLogResource::class,
            AutomationRuleResource::class, DataAudit::class,
        ],
        fn (string $pantalla): bool => $pantalla::canAccess(),
    );

    expect(array_values($abiertas))->toBe([]);
})->with(ROLES_DE_EMPRESA);

// ── Solo los datos de la extractora escogida ─────────────────────────────────

it('muestra en Usuarios solo a la gente de la extractora escogida', function (): void {
    $ana = ($this->personaDe)($this->pajuil, 'almacen');
    $ajeno = ($this->personaDe)($this->otra, 'almacen');

    ($this->entrarA)($this->pajuil, $this->superAdmin);

    Livewire::test(ListUsers::class)
        ->assertCanSeeTableRecords([$ana])
        ->assertCanNotSeeTableRecords([$ajeno]);

    // Ni escribiendo la dirección: editarlo desde aquí le ponía un rol de esta empresa.
    $this->get(UserResource::getUrl('edit', ['record' => $ajeno], tenant: $this->pajuil))->assertNotFound();
});

it('muestra en Roles solo los de la extractora escogida', function (): void {
    ($this->entrarA)($this->pajuil, $this->superAdmin);

    Livewire::test(ListRoles::class)
        ->assertCountTableRecords(count(ROLES_DE_EMPRESA))
        ->assertCanNotSeeTableRecords(Role::where('team_id', $this->otra->id)->get());
});

it('guarda un rol aunque otra extractora tenga uno con el mismo nombre', function (): void {
    ($this->entrarA)($this->pajuil, $this->superAdmin);

    $almacen = Role::where('team_id', $this->pajuil->id)->where('name', 'almacen')->sole();
    $sst = Role::where('team_id', $this->pajuil->id)->where('name', 'sst')->sole();

    Livewire::test(EditRole::class, ['record' => $almacen->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    Livewire::test(EditRole::class, ['record' => $sst->getRouteKey()])
        ->fillForm(['name' => 'almacen'])
        ->call('save')
        ->assertHasFormErrors(['name' => 'unique']);
});

it('muestra en Auditoría lo de la extractora escogida y los cambios a su ficha', function (): void {
    $registro = fn (?Tenant $tenant, string $modelo, string $id): AuditLog => AuditLog::query()->forceCreate([
        'tenant_id' => $tenant?->id,
        'event' => 'updated',
        'auditable_type' => $modelo,
        'auditable_id' => $id,
        'created_at' => now(),
    ]);

    $propio = $registro($this->pajuil, Role::class, (string) Str::uuid7());
    $ficha = $registro(null, Tenant::class, $this->pajuil->id);
    $ajeno = $registro($this->otra, Role::class, (string) Str::uuid7());
    $fichaAjena = $registro(null, Tenant::class, $this->otra->id);

    ($this->entrarA)($this->pajuil, $this->superAdmin);

    Livewire::test(ListAuditLogs::class)
        ->assertCanSeeTableRecords([$propio, $ficha])
        ->assertCanNotSeeTableRecords([$ajeno, $fichaAjena])
        ->assertActionHasUrl('export_csv', route('admin.audit-logs.export', ['tenant_id' => $this->pajuil->id]));

    // Y el CSV baja lo mismo que la tabla, no la auditoría de todas las empresas.
    $csv = $this->get(route('admin.audit-logs.export', ['tenant_id' => $this->pajuil->id]))->assertOk()->streamedContent();

    expect($csv)->toContain($propio->auditable_id)->toContain($this->pajuil->id)
        ->not->toContain($ajeno->auditable_id)->not->toContain($this->otra->id);
});

it('filtra por empresa todas las demás pantallas', function (): void {
    // Las que no usan el filtro de Filament, porque su tabla no cuelga de la empresa: las
    // tres de arriba lo hacen a mano, y el catálogo de permisos es uno solo para todas.
    $sinFiltro = array_filter(
        Filament::getPanel('admin')->getResources(),
        fn (string $recurso): bool => ! $recurso::isScopedToTenant(),
    );

    expect(array_values($sinFiltro))->toEqualCanonicalizing([
        UserResource::class, RoleResource::class, PermissionResource::class, AuditLogResource::class,
    ]);
});
