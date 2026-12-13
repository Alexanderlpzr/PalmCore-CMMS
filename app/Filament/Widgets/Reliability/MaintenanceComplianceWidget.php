<?php

namespace App\Filament\Widgets\Reliability;

use App\Domain\Analytics\Services\AnalyticsService;
use App\Filament\Resources\Maintenance\WorkOrder\WorkOrderResource;
use App\Models\WorkOrder;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Leading maintenance-management indicators (as opposed to the lagging
 * reliability KPIs): are we keeping up with preventive maintenance, and is the
 * work mix trending proactive? These are the numbers an engineer acts on to
 * prevent failures, not just measure them after the fact.
 */
class MaintenanceComplianceWidget extends BaseWidget
{
    protected ?string $pollingInterval = null;

    protected static ?int $sort = 20;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.fronda-stats';

    protected function getStats(): array
    {
        $service = app(AnalyticsService::class);
        $tenantId = Filament::getTenant()->id;

        $compliance = $service->preventiveCompliance($tenantId);
        $mix = $service->plannedVsCorrective($tenantId);

        return [
            $this->complianceStat($compliance),
            $this->overdueStat($compliance),
            $this->mixStat($mix),
            $this->openWorkOrdersStat($tenantId),
        ];
    }

    /**
     * @param  array{total: int, on_schedule: int, overdue: int, compliance: ?float}  $compliance
     */
    private function complianceStat(array $compliance): Stat
    {
        if ($compliance['compliance'] === null) {
            return Stat::make('Cumplimiento de preventivo', 'Sin planes activos')
                ->description('Crea planes de mantenimiento para medir la adherencia')
                ->color('gray');
        }

        $pct = $compliance['compliance'];

        return Stat::make('Cumplimiento de preventivo', number_format((float) $pct, 1, ',', '.').' %')
            ->description("{$compliance['on_schedule']} al día · {$compliance['overdue']} vencidos")
            ->descriptionIcon($pct >= 90 ? 'heroicon-m-check-circle' : 'heroicon-m-exclamation-triangle')
            ->color($pct >= 90 ? 'success' : ($pct >= 70 ? 'warning' : 'danger'));
    }

    /**
     * @param  array{total: int, on_schedule: int, overdue: int, compliance: ?float}  $compliance
     */
    private function overdueStat(array $compliance): Stat
    {
        $overdue = $compliance['overdue'];

        return Stat::make('Preventivos vencidos', (string) $overdue)
            ->description($overdue === 0 ? 'Todo el plan al día' : 'Requieren programarse cuanto antes')
            ->color($overdue === 0 ? 'success' : ($overdue <= 3 ? 'warning' : 'danger'));
    }

    /** Lo pendiente hoy: las órdenes abiertas, con las que ya pasaron su fecha. */
    private function openWorkOrdersStat(string $tenantId): Stat
    {
        $open = WorkOrder::query()->where('tenant_id', $tenantId)->open();
        $count = (clone $open)->count();
        $late = (clone $open)->whereNotNull('planned_end_at')->where('planned_end_at', '<', plant_clock())->count();

        return Stat::make('OT abiertas', (string) $count)
            ->description($count === 0 ? 'Nada pendiente' : ($late > 0 ? "{$late} pasadas de su fecha planeada" : 'Ninguna vencida'))
            ->url(WorkOrderResource::getUrl('index'))
            ->color($late > 0 ? 'warning' : 'primary');
    }

    /**
     * @param  array{preventive: int, corrective: int, total: int, preventive_pct: ?float}  $mix
     */
    private function mixStat(array $mix): Stat
    {
        if ($mix['preventive_pct'] === null) {
            return Stat::make('Preventivo vs correctivo', 'Sin OT cerradas')
                ->description('Últimos 12 meses')
                ->color('gray');
        }

        $pct = $mix['preventive_pct'];

        return Stat::make('Preventivo vs correctivo', number_format((float) $pct, 1, ',', '.').' % preventivo')
            ->description("{$mix['preventive']} preventivas · {$mix['corrective']} correctivas (12 meses)")
            ->descriptionIcon('heroicon-m-wrench-screwdriver')
            ->color($pct >= 70 ? 'success' : ($pct >= 50 ? 'warning' : 'danger'));
    }
}
