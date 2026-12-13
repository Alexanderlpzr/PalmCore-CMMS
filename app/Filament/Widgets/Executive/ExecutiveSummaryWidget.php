<?php

namespace App\Filament\Widgets\Executive;

use App\Domain\Analytics\Services\ExecutiveDashboardService;
use App\Domain\Analytics\Support\DashboardPeriod;
use Filament\Facades\Filament;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ExecutiveSummaryWidget extends BaseWidget
{
    protected string $view = 'filament.widgets.fronda-stats';

    use InteractsWithPageFilters;

    protected ?string $pollingInterval = null;

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        [$from, $to] = DashboardPeriod::resolve($this->pageFilters);
        $summary = app(ExecutiveDashboardService::class)->summary(Filament::getTenant()->id, $from, $to);

        return [
            Stat::make('Disponibilidad', number_format((float) $summary['availability'], 1, ',', '.').' %')
                ->color($summary['availability'] >= 90 ? 'success' : ($summary['availability'] >= 75 ? 'warning' : 'danger')),

            Stat::make('MTBF', number_format($summary['mtbf_hours'], 0, ',', '.').' h')
                ->description('Tiempo medio entre fallas'),

            Stat::make('MTTR', number_format($summary['mttr_hours'], 1, ',', '.').' h')
                ->description('Tiempo medio de reparación'),

            Stat::make('OT Abiertas', (string) $summary['open_work_orders'])
                ->description('Órdenes de trabajo activas'),

            Stat::make('Preventivos vencidos', (string) $summary['overdue_preventives'])
                ->color($summary['overdue_preventives'] > 0 ? 'danger' : 'success'),

            Stat::make('Costo mensual', '$ '.number_format($summary['monthly_cost'], 0, ',', '.'))
                ->description('Mantenimiento total — '.DashboardPeriod::labelForSnapshot($this->pageFilters)),
        ];
    }
}
