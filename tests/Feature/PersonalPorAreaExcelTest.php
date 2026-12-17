<?php

use App\Domain\HumanResources\Enums\BonusType;
use App\Domain\HumanResources\Enums\PayrollParameter;
use App\Domain\HumanResources\Services\PayrollParameterService;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Spatie\Permission\PermissionRegistrar;

/*
 * «Personal por área»: el Excel de salarios, auxilio y bonos que solo descarga el
 * superadministrador. Se prueba que agrupe y sume bien, que no cuente bonos vencidos ni
 * futuros, que no invente el auxilio y que nadie más pueda bajarlo.
 */

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->travelTo(Carbon::parse('2026-12-16 15:00', 'UTC'));

    $this->tenant = Tenant::factory()->create();
    app(TenantRolesSeeder::class)->run($this->tenant);
    setPermissionsTeamId($this->tenant->id);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function entrarAPersonalPorArea(Tenant $tenant, ?string $role = null): void
{
    $user = User::factory()->create(['is_active' => true, 'is_super_admin' => $role === null]);
    $user->tenants()->attach($tenant->id, ['joined_at' => now()]);

    if ($role !== null) {
        setPermissionsTeamId($tenant->id);
        $user->assignRole($role);
    }

    test()->actingAs($user->fresh());
    Filament::setTenant($tenant);
}

function salarioMinimoYTope(Tenant $tenant): void
{
    $parameters = app(PayrollParameterService::class);
    $parameters->setValue(PayrollParameter::Smlmv, 1_423_500, Carbon::parse('2026-01-01'), $tenant->id);
    $parameters->setValue(PayrollParameter::TransportAllowanceMaxSmlmv, 2, Carbon::parse('2026-01-01'), $tenant->id);
}

/** @return list<list<mixed>> las filas de la hoja que bajó el botón */
function filasDePersonalPorArea(): array
{
    $componente = Livewire::test(ListEmployees::class)
        ->callAction('personalPorArea')
        ->assertFileDownloaded('PERSONAL-POR-AREA-2026-12-16.xlsx');

    $ruta = tempnam(sys_get_temp_dir(), 'porarea').'.xlsx';
    file_put_contents($ruta, base64_decode($componente->effects['download']['content']));
    $lector = new XlsxReader;
    $lector->open($ruta);
    $filas = [];

    foreach ($lector->getSheetIterator() as $hoja) {
        foreach ($hoja->getRowIterator() as $fila) {
            $filas[] = $fila->toArray();
        }
    }

    $lector->close();
    unlink($ruta);

    return $filas;
}

/** @return list<mixed>|null la fila que empieza con ese texto */
function filaQueEmpiezaCon(array $filas, string $inicio): ?array
{
    return collect($filas)->first(fn (array $fila): bool => (string) ($fila[0] ?? '') === $inicio);
}

it('agrupa a los activos por área específica, con subtotales y el total de la empresa', function (): void {
    salarioMinimoYTope($this->tenant);

    $operario = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'employee_code' => '001',
        'first_name' => 'Fermin',
        'last_name' => 'Beltran',
        'document_number' => '1065432100',
        'position' => 'Operario de Proceso I',
        'area_specific' => 'procesos',
        'base_salary' => 1_750_905,
        'hire_date' => '2020-03-02',
        'contract_type' => 'indefinido',
    ]);
    Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'position' => 'Operario de Proceso II',
        'area_specific' => 'procesos',
        'base_salary' => 1_800_000,
        'transport_allowance_override' => false,
    ]);
    Employee::factory()->supervisor()->create(['tenant_id' => $this->tenant->id, 'area_specific' => 'mantenimiento']);
    Employee::factory()->create(['tenant_id' => $this->tenant->id, 'area_specific' => null, 'base_salary' => 1_500_000]);
    Employee::factory()->retired()->create(['tenant_id' => $this->tenant->id, 'area_specific' => 'procesos', 'last_name' => 'Retirado']);
    Employee::factory()->create(['tenant_id' => Tenant::factory(), 'area_specific' => 'procesos', 'last_name' => 'Ajeno']);

    EmployeeBonus::factory()->forEmployee($operario)->of(BonusType::Vivienda, 200_000, '2026-12-01', '2026-12-31')->create(['effective_to' => null]);
    EmployeeBonus::factory()->forEmployee($operario)->of(BonusType::Constitutiva, 50_000, '2026-12-01', '2026-12-31')->create();
    EmployeeBonus::factory()->forEmployee($operario)->of(BonusType::Constitutiva, 999_000, '2026-11-01', '2026-11-30')->create();
    EmployeeBonus::factory()->forEmployee($operario)->of(BonusType::NoConstitutiva, 777_000, '2027-01-01', '2027-01-31')->create();

    entrarAPersonalPorArea($this->tenant);
    $filas = filasDePersonalPorArea();
    $titulos = collect($filas)->pluck(0)->filter(fn ($celda): bool => str_contains((string) $celda, ' · '))->values()->all();

    expect($titulos)->toBe(['Procesos · 2 trabajadores', 'Mantenimiento · 1 trabajador', 'Sin área · 1 trabajador'])
        ->and(filaQueEmpiezaCon($filas, '001'))->toBe([
            '001', 'Fermin Beltran', '1065432100', 'Operario de Proceso I', 'Procesos',
            1_750_905, '2020-03-02', 'Término indefinido', 'Sí', 'Sí', 250_000,
        ])
        ->and(filaQueEmpiezaCon($filas, 'Subtotal Procesos'))->toBe([
            'Subtotal Procesos', '', '', '', '', 3_550_905, '', '', '1 de 2', '1 de 2', 250_000,
        ])
        ->and(array_slice(filaQueEmpiezaCon($filas, 'Subtotal Mantenimiento'), 5))->toBe([3_551_508, '', '', '0 de 1', '0 de 1', 0])
        ->and(filaQueEmpiezaCon($filas, 'Total de la empresa')[5])->toBe(3_550_905 + 3_551_508 + 1_500_000)
        ->and(json_encode($filas))->not->toContain('Retirado')->not->toContain('Ajeno');
});

it('sin el salario mínimo cargado no inventa el auxilio, salvo la excepción de la ficha', function (): void {
    Employee::factory()->create(['tenant_id' => $this->tenant->id, 'employee_code' => '010', 'area_specific' => 'calidad']);
    Employee::factory()->create(['tenant_id' => $this->tenant->id, 'employee_code' => '011', 'area_specific' => 'calidad', 'transport_allowance_override' => true]);

    entrarAPersonalPorArea($this->tenant);
    $filas = filasDePersonalPorArea();

    expect(filaQueEmpiezaCon($filas, '010')[8])->toBe('Sin parámetros')
        ->and(filaQueEmpiezaCon($filas, '011')[8])->toBe('Sí');
});

it('quien ve el personal sin ser superadministrador no tiene el botón', function (string $rol): void {
    entrarAPersonalPorArea($this->tenant, $rol);

    Livewire::test(ListEmployees::class)
        ->assertActionVisible('exportarExcel')
        ->assertActionHidden('personalPorArea');
})->with(['talento-humano', 'direccion-administrativa']);
