<?php

use App\Domain\Analytics\Services\ExecutiveDashboardService;
use App\Domain\Analytics\Services\MaintenanceCostReportService;
use App\Domain\Analytics\Support\DashboardPeriod;
use App\Domain\Maintenance\Enums\WorkOrderStatus;
use App\Domain\Maintenance\Enums\WorkOrderType;
use App\Events\WorkOrderStatusChanged;
use App\Filament\Filters\DateRangeFilter;
use App\Filament\Filters\PayrollPeriodFilter;
use App\Filament\Pages\FrutaRecibida;
use App\Filament\Pages\GastosDeMantenimiento;
use App\Filament\Widgets\Lists\DowntimeKpis;
use App\Filament\Widgets\Lists\WorkOrderKpis;
use App\Listeners\CreateBudgetExpenseFromWorkOrderListener;
use App\Models\Equipment;
use App\Models\MaintenanceBudgetExpense;
use App\Models\Plant;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * El servidor corre en UTC y la última noche del mes, desde las 7, para él ya es el mes
 * siguiente: los filtros abrían en enero, las tarjetas del mes salían en cero y lo cerrado esa
 * noche se cargaba al presupuesto de enero (2026-12-13).
 */
beforeEach(function (): void {
    // 31 de diciembre, 8 de la noche en la planta; 1 de enero de 2027 en el servidor.
    $this->travelTo(Carbon::parse('2027-01-01 01:00:00', 'UTC'));

    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Bogota']);
    $this->plant = Plant::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->equipment = Equipment::factory()->create(['tenant_id' => $this->tenant->id, 'plant_id' => $this->plant->id]);

    $this->actingAs(User::factory()->create(['is_active' => true, 'is_super_admin' => true]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->tenant);
});

function ordenCerrada(string $utc, float $cost): WorkOrder
{
    return WorkOrder::factory()->create([
        'tenant_id' => test()->tenant->id,
        'plant_id' => test()->plant->id,
        'equipment_id' => test()->equipment->id,
        'work_order_type' => WorkOrderType::Corrective->value,
        'status' => WorkOrderStatus::Closed->value,
        'created_at' => $utc,
        'completed_at' => $utc,
        'closed_at' => $utc,
        'actual_cost_labor' => $cost,
        'actual_cost_total' => $cost,
    ]);
}

it('los filtros por mes siguen en el mes de la planta', function (): void {
    expect(PayrollPeriodFilter::window(['preset' => 'mes']))->toBe(['2026-12-01', '2026-12-31'])
        ->and(PayrollPeriodFilter::window(['preset' => 'ultimos_7']))->toBe(['2026-12-25', '2026-12-31'])
        ->and(array_key_first(DateRangeFilter::periodOptions()['Meses']))->toBe('mes:2026-12')
        ->and(DashboardPeriod::yearOptions())->not->toHaveKey(2027);

    Livewire::test(GastosDeMantenimiento::class)->assertSet('filters.year', 2026)->assertSet('filters.month', 12);
    Livewire::test(FrutaRecibida::class)->assertSet('year', 2026);
});

it('las tarjetas del mes cuentan desde el primero en la planta', function (): void {
    ordenCerrada('2026-12-01 04:00:00', 100);  // 30 de noviembre, 11 de la noche: no es de diciembre
    ordenCerrada('2026-12-15 15:00:00', 200);
    ordenCerrada('2027-01-01 00:30:00', 300);  // esta noche, 7:30

    Livewire::test(WorkOrderKpis::class)
        ->assertSee('Desde el 1 de diciembre')
        ->assertSee('$ 500')
        ->assertViewHas('bars', fn (array $bars): bool => str_starts_with($bars['labels'][5], 'Dic')
            && array_slice($bars['series'][0]['values'], 4) === [1, 2]);

    Livewire::test(DowntimeKpis::class)->assertSee('desde el 1 de diciembre');
});

it('lo cerrado la última noche es gasto de ese mes en todos los informes', function (): void {
    $order = ordenCerrada('2027-01-01 00:30:00', 300);

    app(CreateBudgetExpenseFromWorkOrderListener::class)->handle(new WorkOrderStatusChanged($order, WorkOrderStatus::Closed));
    $costs = app(MaintenanceCostReportService::class);

    expect(MaintenanceBudgetExpense::query()->sole()->expense_date->toDateString())->toBe('2026-12-31')
        ->and($costs->monthlyReport($this->tenant->id, $this->plant->id, 2026, 12)['total'])->toBe(300.0)
        ->and($costs->monthlyReport($this->tenant->id, $this->plant->id, 2027, 1)['total'])->toBe(0.0)
        ->and(app(ExecutiveDashboardService::class)->summary($this->tenant->id)['monthly_cost'])->toBe(300.0)
        ->and(collect(app(ExecutiveDashboardService::class)->trends($this->tenant->id))->last())->toMatchArray(['month' => '2026-12', 'cost' => 300.0]);
});
