<?php

namespace App\Domain\Analytics\Services;

use App\Domain\Maintenance\Enums\WorkOrderType;
use App\Models\MaintenanceBudget;
use App\Models\WorkOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Cuánto se gastó en mantenimiento en un mes, contra lo que había para gastar.
 *
 * El gasto se reconoce cuando el trabajo se completó (`completed_at`), no cuando
 * la OT se creó: una orden abierta en junio y cerrada en julio es gasto de julio,
 * que es como lo lee un control de presupuesto.
 *
 * Todo se arma sobre los cuatro componentes de costo de cada OT —mano de obra,
 * repuestos, consumibles y terceros— de modo que el desglose siempre suma al
 * total y el total siempre suma a lo repartido por tipo. Sin esa disciplina, un
 * reporte de presupuesto donde los números no cuadran no sirve para presentarlo.
 */
class MaintenanceCostReportService
{
    /**
     * @return array{
     *     year: int,
     *     month: int,
     *     period_label: string,
     *     work_order_count: int,
     *     total: float,
     *     labor: float,
     *     parts: float,
     *     consumables: float,
     *     external: float,
     *     by_type: array{corrective: float, preventive: float, predictive: float, other: float},
     *     budget: ?float,
     *     remaining: ?float,
     *     percent_used: ?float,
     *     is_over_budget: bool,
     * }
     */
    public function monthlyReport(string $tenantId, string $plantId, int $year, int $month): array
    {
        return array_values($this->monthlyReports($tenantId, $plantId, $year, $month))[0];
    }

    /**
     * El mismo informe de varios meses seguidos, sumado por la base en una sola consulta: un
     * tablero del año pedía doce veces las órdenes completas solo para sumarlas.
     *
     * @return array<string, array<string, mixed>> «2026-07» => lo que devuelve `monthlyReport()`
     */
    public function monthlyReports(string $tenantId, string $plantId, int $year, int $month, int $months = 1): array
    {
        $first = Carbon::create($year, $month, 1)->startOfMonth();
        $last = $first->copy()->addMonths($months - 1)->endOfMonth();

        $costs = WorkOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('plant_id', $plantId)
            ->whereNull('deleted_at')
            ->whereBetween('completed_at', [plant_instant($first), plant_instant($last)])
            ->groupByRaw('period, work_order_type')
            ->toBase()
            ->selectRaw("to_char(completed_at at time zone ?, 'YYYY-MM') as period, work_order_type, count(*) as orders", [plant_timezone()])
            ->selectRaw('coalesce(sum(actual_cost_labor), 0) as labor, coalesce(sum(actual_cost_parts), 0) as parts')
            ->selectRaw('coalesce(sum(actual_cost_consumables), 0) as consumables, coalesce(sum(actual_cost_external), 0) as external')
            ->get()
            ->groupBy('period');

        $budgets = MaintenanceBudget::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('plant_id', $plantId)
            ->whereRaw('year * 12 + month between ? and ?', [$first->year * 12 + $first->month, $last->year * 12 + $last->month])
            ->get(['year', 'month', 'amount'])
            ->keyBy(fn (MaintenanceBudget $budget): string => sprintf('%04d-%02d', $budget->year, $budget->month));

        $reports = [];

        for ($i = 0; $i < $months; $i++) {
            $date = $first->copy()->addMonths($i);
            $period = $date->format('Y-m');
            $amount = $budgets->get($period)?->amount;
            $reports[$period] = $this->report($date, $costs->get($period, collect()), $amount === null ? null : (float) $amount);
        }

        return $reports;
    }

    /**
     * @param  Collection<int, object>  $costs  las sumas del mes, un renglón por tipo de orden
     * @return array<string, mixed>
     */
    private function report(Carbon $month, Collection $costs, ?float $budget): array
    {
        $labor = round((float) $costs->sum('labor'), 2);
        $parts = round((float) $costs->sum('parts'), 2);
        $consumables = round((float) $costs->sum('consumables'), 2);
        $external = round((float) $costs->sum('external'), 2);
        $total = round($labor + $parts + $consumables + $external, 2);

        return [
            'year' => $month->year,
            'month' => $month->month,
            'period_label' => $month->format('Y-m'),
            'work_order_count' => (int) $costs->sum('orders'),
            'total' => $total,
            'labor' => $labor,
            'parts' => $parts,
            'consumables' => $consumables,
            'external' => $external,
            'by_type' => $this->byType($costs),
            'budget' => $budget,
            'remaining' => $budget !== null ? round($budget - $total, 2) : null,
            'percent_used' => $budget !== null && $budget > 0 ? round($total / $budget * 100, 1) : null,
            'is_over_budget' => $budget !== null && $total > $budget,
        ];
    }

    /**
     * Las OTs del mes con su costo, para la lista y la exportación. Ordenadas de
     * más cara a más barata: la que más pesó en el presupuesto, arriba.
     *
     * @return Collection<int, WorkOrder>
     */
    public function completedWorkOrders(string $tenantId, string $plantId, int $year, int $month): Collection
    {
        $from = Carbon::create($year, $month, 1)->startOfMonth();
        $to = $from->copy()->endOfMonth();

        return WorkOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('plant_id', $plantId)
            ->whereNull('deleted_at')
            ->whereNotNull('completed_at')
            ->whereBetween('completed_at', [plant_instant($from), plant_instant($to)])
            ->with(['equipment', 'area'])
            ->orderByDesc('actual_cost_total')
            ->get();
    }

    /**
     * @param  Collection<int, object>  $costs
     * @return array{corrective: float, preventive: float, predictive: float, other: float}
     */
    private function byType(Collection $costs): array
    {
        $buckets = ['corrective' => 0.0, 'preventive' => 0.0, 'predictive' => 0.0, 'other' => 0.0];

        foreach ($costs as $row) {
            // Una emergencia es un correctivo que no pudo esperar: cuenta en el
            // mismo balde para no partir el gasto reactivo en dos líneas.
            $bucket = match (WorkOrderType::tryFrom((string) $row->work_order_type)) {
                WorkOrderType::Corrective, WorkOrderType::Emergency => 'corrective',
                WorkOrderType::Preventive => 'preventive',
                WorkOrderType::Predictive => 'predictive',
                default => 'other',
            };

            $buckets[$bucket] += (float) $row->labor + (float) $row->parts + (float) $row->consumables + (float) $row->external;
        }

        return array_map(fn (float $v): float => round($v, 2), $buckets);
    }
}
