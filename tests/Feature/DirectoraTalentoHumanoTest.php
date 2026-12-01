<?php

use App\Domain\HumanResources\Enums\PayrollRunStatus;
use App\Filament\Pages\Alimentacion;
use App\Filament\Pages\Certificados;
use App\Filament\Pages\CostoDePersonal;
use App\Filament\Pages\CuadroCruce;
use App\Filament\Pages\FactorDeHoras;
use App\Filament\Pages\HorasConfirmadas;
use App\Filament\Pages\HorasExtras;
use App\Filament\Pages\Inicio;
use App\Filament\Pages\Porteria;
use App\Filament\Pages\RevisarHoras;
use App\Filament\Pages\TableroTalentoHumano;
use App\Filament\Resources\AttendanceDays\Pages\ListAttendanceDays;
use App\Filament\Resources\AttendanceScans\Pages\ListAttendanceScans;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Employees\Pages\CreateEmployee;
use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\Employees\RelationManagers\BonusesRelationManager;
use App\Filament\Resources\Employees\RelationManagers\DeductionsRelationManager;
use App\Filament\Resources\Employees\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Employees\RelationManagers\NoveltiesRelationManager;
use App\Filament\Resources\Employees\RelationManagers\OvertimeRelationManager;
use App\Filament\Resources\Employees\RelationManagers\QrCodesRelationManager;
use App\Filament\Resources\Holidays\Pages\ListHolidays;
use App\Filament\Resources\PayrollConcepts\Pages\ListPayrollConcepts;
use App\Filament\Resources\PayrollParameters\Pages\ListPayrollParameters;
use App\Filament\Resources\PayrollRuns\Pages\EditPayrollRun;
use App\Filament\Resources\PayrollRuns\Pages\ListPayrollRuns;
use App\Filament\Resources\PayrollRuns\Pages\ViewPayrollRun;
use App\Filament\Resources\PayrollRuns\PayrollRunResource;
use App\Filament\Resources\PayrollRuns\RelationManagers\EntriesRelationManager;
use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\AttendanceDay;
use App\Models\AttendanceScan;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\EmployeeDeduction;
use App\Models\EmployeeDocument;
use App\Models\EmployeeNovelty;
use App\Models\EmployeeQrCode;
use App\Models\Holiday;
use App\Models\PayrollConcept;
use App\Models\PayrollEntry;
use App\Models\PayrollParameterVersion;
use App\Models\PayrollRun;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * La Directora Administrativa consulta todo Talento Humano —salarios y exámenes médicos
 * incluidos— y no puede cambiar nada (2026-12-01). La prueba recorre cada pantalla y falla
 * si aparece un botón que no sea de mirar o descargar.
 */

/** Lo que puede haber en pantalla: mirar, descargar, moverse. */
const SOLO_MIRAR = [
    'view', 'back', 'detalleTrabajador', 'hoja', 'dias', 'dia', 'verFormato', 'pdf', 'excel', 'excelTodos', 'excelPago', 'excelTabla',
    'exportarExcel', 'formatoHoras', 'formatoPdf', 'formatoExcel', 'certificados', 'download', 'desprendible', 'desprendiblesExcel',
    'openFilters', 'applyFilters', 'resetFilters', 'openColumnManager', 'applyColumnManager', 'reorderRecords', 'toggleColumns',
];

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00'));
    Storage::fake(private_files_disk());

    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Bogota']);
    app(TenantRolesSeeder::class)->run($this->tenant);
    setPermissionsTeamId($this->tenant->id);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    CurrentTenant::set($this->tenant);

    $this->entra = function (string $rol): User {
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $user->assignRole($rol);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->tenant);

        return $user;
    };

    $de = ['tenant_id' => $this->tenant->id];
    $this->trabajador = Employee::factory()->create([...$de, 'first_name' => 'Rosalba', 'last_name' => 'Quintero', 'base_salary' => 2_345_678]);
    $suyo = [...$de, 'employee_id' => $this->trabajador->id];
    $this->dia = AttendanceDay::factory()->create([...$suyo, 'work_date' => '2026-11-30']);
    $this->marca = AttendanceScan::factory()->create($suyo);
    $this->novedad = EmployeeNovelty::factory()->create($suyo);
    $this->bono = EmployeeBonus::factory()->create($suyo);
    $this->descuento = EmployeeDeduction::factory()->create($suyo);
    $this->documento = EmployeeDocument::factory()->create([...$suyo, 'title' => 'Examen médico de ingreso', 'uploaded_by' => null]);
    $this->carne = EmployeeQrCode::factory()->create($suyo);
    $this->nomina = PayrollRun::factory()->create([...$de, 'name' => 'Nómina de noviembre', 'calculated_at' => now()]);
    $this->renglon = PayrollEntry::factory()->create([...$suyo, 'payroll_run_id' => $this->nomina->id]);
    $this->festivo = Holiday::factory()->create();
    $this->concepto = PayrollConcept::factory()->create($de);
    $this->parametro = PayrollParameterVersion::factory()->create($de);

    /** Los nombres de las acciones que la pantalla ofrece, para cada fila, arriba y en lote. */
    $this->ofrece = function ($livewire): array {
        $component = $livewire->instance();
        $planas = fn (array $actions): array => collect($actions)->flatMap(fn ($a) => $a instanceof ActionGroup ? $a->getFlatActions() : [$a])->all();
        $visibles = collect();

        if (method_exists($component, 'getCachedHeaderActions')) {
            $visibles = $visibles->merge(collect($planas($component->getCachedHeaderActions()))->filter(fn (Action $a): bool => $a->isVisible()));
        }

        if (method_exists($component, 'getTable')) {
            $table = $component->getTable();

            foreach ([...$planas($table->getHeaderActions()), ...$planas($table->getToolbarActions()), ...$planas($table->getEmptyStateActions())] as $action) {
                $visibles = $visibles->when($action->isVisible(), fn ($c) => $c->push($action));
            }

            foreach ($table->getRecords() as $record) {
                foreach ($table->getRecordActions() as $grupo) {
                    $fila = $grupo->getClone()->record($record);

                    foreach ($planas([$fila]) as $fila) {
                        $fila->record($record);
                        $visibles = $visibles->when($fila->isVisible(), fn ($c) => $c->push($fila));
                    }
                }
            }
        }

        return $visibles->map(fn (Action $a): string => $a->getName())->unique()->values()->all();
    };
});

it('opens every human resources screen and offers nothing that writes', function (string $pagina): void {
    ($this->entra)('direccion-administrativa');

    $livewire = Livewire::test($pagina)->assertOk();

    expect(array_values(array_diff(($this->ofrece)($livewire), SOLO_MIRAR)))->toBe([]);
})->with([
    TableroTalentoHumano::class, CostoDePersonal::class, RevisarHoras::class, HorasConfirmadas::class, HorasExtras::class,
    Alimentacion::class, FactorDeHoras::class, Certificados::class, ListEmployees::class, ListAttendanceDays::class,
    ListAttendanceScans::class, ListPayrollRuns::class, ListPayrollParameters::class, ListPayrollConcepts::class, ListHolidays::class,
]);

it('opens the file of the worker with everything, and nothing that writes', function (): void {
    ($this->entra)('direccion-administrativa');

    $ficha = Livewire::test(ViewEmployee::class, ['record' => $this->trabajador->getRouteKey()])
        ->assertOk()
        ->assertSee('Rosalba')
        ->assertSchemaStateSet(['base_salary' => 2345678])
        ->assertFormFieldDisabled('base_salary');

    expect(array_values(array_diff(($this->ofrece)($ficha), SOLO_MIRAR)))->toBe([])
        ->and(EmployeeResource::fileUrl($this->trabajador))->toBe(EmployeeResource::getUrl('view', ['record' => $this->trabajador]));
});

it('reads every tab of the file without being able to write in it', function (string $pestana): void {
    ($this->entra)('direccion-administrativa');

    expect($pestana::canViewForRecord($this->trabajador, ViewEmployee::class))->toBeTrue();

    foreach ([ViewEmployee::class, EditEmployee::class] as $desde) {
        $livewire = Livewire::test($pestana, ['ownerRecord' => $this->trabajador, 'pageClass' => $desde])->assertOk();
        expect(array_values(array_diff(($this->ofrece)($livewire), SOLO_MIRAR)))->toBe([]);
    }
})->with([
    QrCodesRelationManager::class, OvertimeRelationManager::class, DocumentsRelationManager::class,
    NoveltiesRelationManager::class, BonusesRelationManager::class, DeductionsRelationManager::class,
]);

it('sees the medical exam and downloads it, but never the badge code', function (): void {
    ($this->entra)('direccion-administrativa');
    Storage::disk(private_files_disk())->put($this->documento->file_path, 'contenido');

    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $this->trabajador, 'pageClass' => ViewEmployee::class])
        ->assertSee('Examen médico de ingreso');

    $this->get(route('employee-documents.download', $this->documento))->assertOk();

    // Con el código se marca en la puerta por otro.
    Livewire::test(QrCodesRelationManager::class, ['ownerRecord' => $this->trabajador, 'pageClass' => ViewEmployee::class])
        ->assertTableColumnHidden('qr');
});

it('opens the payroll without being able to touch it', function (): void {
    ($this->entra)('direccion-administrativa');

    $nomina = Livewire::test(ViewPayrollRun::class, ['record' => $this->nomina->getRouteKey()])->assertOk();
    $renglones = Livewire::test(EntriesRelationManager::class, ['ownerRecord' => $this->nomina, 'pageClass' => ViewPayrollRun::class])->assertOk();

    expect(array_values(array_diff([...($this->ofrece)($nomina), ...($this->ofrece)($renglones)], SOLO_MIRAR)))->toBe([]);
});

it('cannot reach the edit screens by their address', function (): void {
    ($this->entra)('direccion-administrativa');

    Livewire::test(EditEmployee::class, ['record' => $this->trabajador->getRouteKey()])->assertForbidden();
    Livewire::test(CreateEmployee::class)->assertForbidden();
    Livewire::test(EditPayrollRun::class, ['record' => $this->nomina->getRouteKey()])->assertForbidden();

    expect(Porteria::canAccess())->toBeFalse()
        ->and(Certificados::canIssue())->toBeFalse();
});

it('is denied every ability that writes, record by record', function (): void {
    $directora = ($this->entra)('direccion-administrativa');
    $gate = Gate::forUser($directora);
    $puede = [];

    foreach ([$this->trabajador, $this->dia, $this->marca, $this->novedad, $this->bono, $this->descuento, $this->documento, $this->nomina, $this->renglon, $this->festivo, $this->concepto, $this->parametro] as $registro) {
        foreach (['update', 'delete', 'restore', 'forceDelete', 'confirm', 'correct', 'editConfirmed', 'tag', 'reopen', 'calculate', 'close', 'manageQrCode'] as $habilidad) {
            if (method_exists(Gate::getPolicyFor($registro), $habilidad) && $gate->allows($habilidad, $registro)) {
                $puede[] = class_basename($registro)."::{$habilidad}";
            }
        }

        foreach (['create', 'deleteAny', 'restoreAny', 'forceDeleteAny', 'build'] as $habilidad) {
            if (method_exists(Gate::getPolicyFor($registro), $habilidad) && $gate->allows($habilidad, $registro::class)) {
                $puede[] = class_basename($registro)."::{$habilidad}";
            }
        }
    }

    expect($puede)->toBe([]);
});

it('cannot issue a certificate or change who signs, even calling it directly', function (): void {
    ($this->entra)('direccion-administrativa');

    Livewire::test(Certificados::class)
        ->assertActionHidden('quienExpide')
        ->assertDontSee('Expedir y descargar el Word')
        ->call('expedir')
        ->assertForbidden();

    expect(EmployeeDocument::count())->toBe(1);
});

it('does not confirm a day from the week review', function (): void {
    ($this->entra)('direccion-administrativa');
    $antes = $this->dia->refresh()->status;

    Livewire::test(RevisarHoras::class)
        ->mountAction('dia', ['day' => $this->dia->id])
        ->call('callMountedAction');

    expect($this->dia->refresh()->status)->toBe($antes);
});

it('still lands on her cross table and keeps her commercial area', function (): void {
    ($this->entra)('direccion-administrativa');

    Livewire::test(Inicio::class)->assertRedirect(CuadroCruce::getUrl());
});

it('does not open the files to the gate, nor human resources to the others', function (): void {
    ($this->entra)('porteria');
    expect(EmployeeResource::fileUrl($this->trabajador))->toBeNull()
        ->and(TableroTalentoHumano::canAccess())->toBeFalse()
        ->and(Certificados::canAccess())->toBeFalse();
    Livewire::test(ViewEmployee::class, ['record' => $this->trabajador->getRouteKey()])->assertForbidden();
    $this->get(route('employee-documents.download', $this->documento))->assertForbidden();

    foreach (['auxiliar-direccion-administrativa', 'gerencia-general', 'administrador-general', 'mantenimiento', 'almacen', 'sst'] as $rol) {
        ($this->entra)($rol);
        expect(EmployeeResource::canViewAny())->toBeFalse()
            ->and(TableroTalentoHumano::canAccess())->toBeFalse()
            ->and(PayrollRunResource::canViewAny())->toBeFalse();
    }
});

it('leaves human resources as it was, and now they can open a closed payroll', function (): void {
    ($this->entra)('talento-humano');
    $cerrada = PayrollRun::factory()->create(['tenant_id' => $this->tenant->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'status' => PayrollRunStatus::Cerrada]);

    expect(EmployeeResource::fileUrl($this->trabajador))->toBe(EmployeeResource::getUrl('edit', ['record' => $this->trabajador]))
        ->and(Certificados::canIssue())->toBeTrue();

    Livewire::test(EditEmployee::class, ['record' => $this->trabajador->getRouteKey()])->assertOk()->assertActionVisible('delete');
    Livewire::test(Certificados::class)->assertActionVisible('quienExpide')->assertSee('Expedir y descargar el Word');
    Livewire::test(ViewPayrollRun::class, ['record' => $cerrada->getRouteKey()])->assertOk();
    Livewire::test(Inicio::class)->assertRedirect(TableroTalentoHumano::getUrl());
});

it('grants the permissions in the migration, without any that writes', function (): void {
    $migracion = file_get_contents(glob(database_path('migrations/*grant_human_resources_view*'))[0]);
    preg_match_all("/'([a-z-]+\.[a-z]+)'/", $migracion, $m);

    expect(array_unique(array_map(fn (string $p): string => explode('.', $p)[1], $m[1])))->toBe(['view']);
});

it('would notice a button that writes: human resources does have them', function (string $pagina): void {
    ($this->entra)('talento-humano');

    expect(array_diff(($this->ofrece)(Livewire::test($pagina)), SOLO_MIRAR))->not->toBe([]);
})->with([HorasExtras::class, Certificados::class, ListEmployees::class, ListAttendanceDays::class, ListPayrollRuns::class, ListHolidays::class]);
