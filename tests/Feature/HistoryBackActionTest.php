<?php

use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * «Volver» lee sus datos de un atributo del botón. La dirección de respaldo iba antes entre
 * comillas dobles dentro de un x-on:click, que llegaban escapadas (\"), y el botón no hacía
 * nada (reportado el 2026-11-05). Los nombres con comillas tampoco pueden dañarlo.
 */

it('writes the back button data so the browser can read it, quotes included', function (): void {
    $this->seed(PermissionSeeder::class);
    $tenant = Tenant::factory()->create();
    app(TenantRolesSeeder::class)->run($tenant);
    setPermissionsTeamId($tenant->id);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    CurrentTenant::set($tenant);

    $rrhh = User::factory()->create(['is_active' => true]);
    $rrhh->tenants()->attach($tenant->id, ['joined_at' => now()]);
    $rrhh->assignRole('talento-humano');
    $this->actingAs($rrhh);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($tenant);

    $empleado = Employee::factory()->create(['tenant_id' => $tenant->id, 'first_name' => 'Ana "La Jefa"', 'last_name' => "D'Angelo <b>"]);
    $html = Livewire::test(ViewEmployee::class, ['record' => $empleado->getKey()])->assertOk()->html();

    preg_match('/data-volver="([^"]*)"/', $html, $match);
    $datos = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);

    expect($datos)->toBeArray()
        ->and($datos['destino'])->toBe(EmployeeResource::getUrl('index'))
        ->and($datos['titulo'])->toContain('"La Jefa"')->toContain("D'Angelo");
});
