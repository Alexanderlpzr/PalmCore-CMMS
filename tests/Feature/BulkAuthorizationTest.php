<?php

use App\Domain\HumanResources\Enums\PayrollRunStatus;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\PayrollParameters\Pages\ListPayrollParameters;
use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * Borrar y restaurar marcando filas respeta los permisos. Filament deja pasar lo que la
 * política no contesta: hasta el 2026-12-01 portería podía borrar trabajadores en lote.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00'));

    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Bogota']);
    app(TenantRolesSeeder::class)->run($this->tenant);
    setPermissionsTeamId($this->tenant->id);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    CurrentTenant::set($this->tenant);

    $this->entra = function (string $rol): User {
        $user = User::factory()->create(['is_active' => true, 'name' => "Cuenta {$rol}"]);
        $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $user->assignRole($rol);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->tenant);

        return $user;
    };
});

it('answers every bulk ability in every policy of both panels', function (string $panel): void {
    $faltan = collect(Filament::getPanel($panel)->getResources())
        ->map(fn (string $resource) => Gate::getPolicyFor($resource::getModel()))
        ->filter()
        ->filter(fn (object $policy): bool => method_exists($policy, 'delete'))
        ->flatMap(fn (object $policy): array => array_map(
            fn (string $ability): ?string => method_exists($policy, $ability) ? null : class_basename($policy).'::'.$ability,
            ['deleteAny', 'restore', 'restoreAny', 'forceDelete', 'forceDeleteAny'],
        ))
        ->filter()->unique()->values()->all();

    expect($faltan)->toBe([]);
})->with(['admin', 'platform']);

it('never lets a role delete in bulk what it cannot delete one by one', function (): void {
    $permitidos = [];

    foreach (Role::query()->where('team_id', $this->tenant->id)->pluck('name') as $rol) {
        $user = ($this->entra)($rol);

        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $model = $resource::getModel();

            if (Gate::getPolicyFor($model) === null || ! $resource::canViewAny()) {
                continue;
            }

            if ($resource::canDeleteAny() && ! Gate::forUser($user)->allows('delete', $model::make())) {
                $permitidos[] = "{$rol}: ".class_basename($model);
            }
        }
    }

    // El estado del registro (nómina cerrada, vigencia cerrada) se mira uno por uno.
    expect($permitidos)->toBe([]);
});

it('does not let the gate delete workers in bulk', function (): void {
    ($this->entra)('porteria');
    $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);

    Livewire::test(ListEmployees::class)->assertActionHidden(TestAction::make('delete')->table()->bulk());

    expect(Employee::find($employee->id))->not->toBeNull();
});

it('still lets human resources do it', function (): void {
    ($this->entra)('talento-humano');
    $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);

    Livewire::test(ListEmployees::class)
        ->selectTableRecords([$employee->id])
        ->callAction(TestAction::make('delete')->table()->bulk());

    expect(Employee::find($employee->id))->toBeNull();
});

it('checks the records one by one, not only the general permission', function (): void {
    ($this->entra)('talento-humano');
    $run = PayrollRun::factory()->create(['tenant_id' => $this->tenant->id, 'status' => PayrollRunStatus::Cerrada]);

    expect(Gate::allows('deleteAny', PayrollRun::class))->toBeTrue()
        ->and(Gate::allows('delete', $run))->toBeFalse()
        ->and(DeleteBulkAction::make()->shouldAuthorizeIndividualRecords())->toBeTrue();
});

it('does not let a reader load the payroll parameters', function (): void {
    ($this->entra)('direccion-administrativa');
    Livewire::test(ListPayrollParameters::class)->assertActionHidden('cargarValoresIniciales');

    ($this->entra)('talento-humano');
    Livewire::test(ListPayrollParameters::class)->assertActionVisible('cargarValoresIniciales');
});
