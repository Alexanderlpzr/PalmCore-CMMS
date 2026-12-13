<?php

use App\Filament\Pages\Kardex;
use App\Filament\Resources\Commercial\SalesDispatch\Pages\ListSalesDispatches;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\Equipment\Pages\ListEquipment;
use App\Filament\Resources\Maintenance\MaintenancePlan\Pages\ListMaintenancePlans;
use App\Filament\Resources\Maintenance\WorkOrder\Pages\ListWorkOrders;
use App\Filament\Resources\Safety\Pages\ListSstFindings;
use App\Models\MaintenancePlan;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Columns\Column;
use Filament\Tables\Enums\FiltersLayout;
use Livewire\Livewire;

/*
 * Las listas abren con lo que se busca a la vista y sus filtros se portan igual en todas
 * (2026-12-12): en Órdenes de trabajo la prioridad y el estado quedaban fuera de la pantalla,
 * y unas listas filtraban solas mientras otras esperaban «Aplicar».
 */

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    $this->user = User::factory()->create(['is_active' => true, 'is_super_admin' => true]);
    $this->user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);

    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->tenant);
});

it('abre con las columnas clave entre las primeras', function (string $page, array $clave, int $entreLasPrimeras): void {
    $visibles = collect(Livewire::test($page)->instance()->getTable()->getVisibleColumns())
        ->map(fn (Column $column): string => $column->getName())
        ->values()
        ->take($entreLasPrimeras)
        ->all();

    expect(array_diff($clave, $visibles))->toBe([]);
})->with([
    'órdenes de trabajo' => [ListWorkOrders::class, ['priority', 'status'], 5],
    'planes' => [ListMaintenancePlans::class, ['hours_remaining', 'schedule.next_due_at'], 5],
    'hallazgos' => [ListSstFindings::class, ['description', 'priority', 'status', 'due_on'], 6],
    'despachos' => [ListSalesDispatches::class, ['status'], 2],
]);

it('filtra al elegir, sin «Aplicar» y con los filtros a la vista', function (string $page): void {
    $table = Livewire::test($page)->instance()->getTable();

    expect($table->hasDeferredFilters())->toBeFalse()
        ->and($table->getFiltersLayout())->toBe(FiltersLayout::AboveContent);
})->with([
    'órdenes de trabajo' => [ListWorkOrders::class],
    'planes' => [ListMaintenancePlans::class],
    'personal' => [ListEmployees::class],
    'kardex' => [Kardex::class],
]);

it('deja los filtros de Equipos tras el icono, que su sección ya está en la barra', function (): void {
    $table = Livewire::test(ListEquipment::class)->instance()->getTable();

    expect($table->hasDeferredFilters())->toBeFalse()
        ->and($table->getFiltersLayout())->toBe(FiltersLayout::Dropdown);
});

it('aplica el filtro de los planes con solo tocarlo', function (): void {
    $activo = MaintenancePlan::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
    $inactivo = MaintenancePlan::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => false]);

    Livewire::test(ListMaintenancePlans::class)
        ->assertCanSeeTableRecords([$activo, $inactivo])
        ->set('tableFilters.is_active.value', true)
        ->assertCanSeeTableRecords([$activo])
        ->assertCanNotSeeTableRecords([$inactivo]);
});
