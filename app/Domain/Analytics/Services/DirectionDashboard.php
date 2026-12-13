<?php

namespace App\Domain\Analytics\Services;

use App\Domain\Commercial\Enums\CommercialProduct;
use App\Domain\Commercial\Enums\DispatchStatus;
use App\Domain\Commercial\Services\AnnualPlanService;
use App\Domain\Commercial\Services\CommercialPlanReport;
use App\Domain\Commercial\Services\MonthlyManagementReport;
use App\Domain\Commercial\Services\OilTankService;
use App\Domain\Commercial\Support\CommercialSettings;
use App\Domain\HumanResources\Services\LaborCostReport;
use App\Models\Employee;
use App\Models\Plant;
use App\Models\PlantMonthlyKpi;
use App\Models\SalesDispatch;
use App\Models\SstFinding;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * El tablero de Dirección: lo que cada área ya calcula en su pantalla, junto, mes a mes.
 *
 *  - Planta: fruta procesada, kWh, disponibilidad y eficiencia (los KPI mensuales).
 *  - Comercial: aceite despachado, facturado y cartera.
 *  - Costos: personal (el mismo cálculo del tablero «Costo de personal»: jornales,
 *    novedades pagadas, recargos, horas extras y alimentación, sin prestaciones) y
 *    mantenimiento (el costo real de las OT cerradas).
 *  - El costo de transformación por tonelada de fruta procesada: personal + mantenimiento.
 *    No es un margen: la compra de fruta, el costo más grande, no está en la plataforma.
 *  - SST: hallazgos abiertos y vencidos; personas: los trabajadores activos.
 *  - Lo comercial contra el plan, del informe de gerencia (el mismo cálculo del cuadro
 *    cruce): cumplimiento por cliente, fruta, cartera por antigüedad y ofertas.
 *  - Lo que requiere atención: una lista corta de lo que está mal, para empezar por ahí.
 *
 * Solo totales: ningún sueldo de una persona sale de aquí.
 */
class DirectionDashboard
{
    public function __construct(
        private readonly LaborCostReport $labor,
        private readonly MaintenanceCostReportService $maintenance,
        private readonly CommercialPlanReport $commercial,
        private readonly OilTankService $tanks,
        private readonly MonthlyManagementReport $managementReport,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Tenant $tenant, int $year, int $month): array
    {
        $tenantId = (string) $tenant->getKey();
        $today = CarbonImmutable::parse(CarbonImmutable::now($tenant->plantTimezone() ?? 'America/Bogota')->toDateString());
        $plants = Plant::withoutGlobalScopes()->where('tenant_id', $tenantId)->get();

        $kpis = PlantMonthlyKpi::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('year', $year)
            ->get()
            ->groupBy('month');

        $oil = $this->commercial->monthTotals($this->commercial->dispatched($tenantId, $year, CommercialProduct::Cpo));
        $invoiced = array_fill(1, 12, 0.0);

        foreach (CommercialProduct::cases() as $product) {
            foreach ($this->commercial->invoicedByMonth($tenantId, $year, $product) as $months) {
                foreach ($months as $m => $value) {
                    $invoiced[$m] = round($invoiced[$m] + $value['amount'], 2);
                }
            }
        }

        $maintenanceByMonth = $this->maintenanceOfYear($tenantId, $plants, $year);
        $months = [];

        foreach (range(1, 12) as $m) {
            $start = CarbonImmutable::create($year, $m, 1);
            $isFuture = $start->greaterThan($today);
            $monthKpis = $kpis->get($m, collect());
            $tons = (float) $monthKpis->sum('processed_tons');
            $personnel = $isFuture ? null : $this->personnel($tenant, $start, $today)['totals']['total'];
            $maintenance = $isFuture ? null : $maintenanceByMonth[$m];
            $cost = $personnel === null ? null : round($personnel + $maintenance['total'], 2);

            $months[$m] = [
                'tons' => round($tons, 2),
                'kwh' => round((float) $monthKpis->sum('kwh_total'), 0),
                'kwh_per_ton' => $tons > 0 ? (float) $monthKpis->sum('kwh_total') / $tons : null,
                'availability' => $monthKpis->avg('availability_percentage'),
                'efficiency' => $monthKpis->avg('efficiency_percentage'),
                'oil' => $oil[$m],
                'invoiced' => $invoiced[$m],
                'personnel' => $personnel,
                'maintenance' => $maintenance['total'] ?? null,
                'maintenance_budget' => $maintenance['budget'] ?? null,
                'cost' => $cost,
                'cost_per_ton' => $cost !== null && $tons > 0 ? $cost / $tons : null,
                'future' => $isFuture,
            ];
        }

        $ytd = array_filter($months, fn (int $m): bool => $m <= $month, ARRAY_FILTER_USE_KEY);
        $sum = fn (string $key): float => round(array_sum(array_map(fn (array $row): float => (float) ($row[$key] ?? 0), $ytd)), 2);
        $ytdTons = $sum('tons');
        $ytdCost = $sum('cost');

        $selected = CarbonImmutable::create($year, $month, 1);
        $personnelMonth = $selected->greaterThan($today) ? null : $this->personnel($tenant, $selected, $today);
        $maintenanceMonth = $selected->greaterThan($today) ? null : $maintenanceByMonth[$month];
        $aging = $this->commercial->aging($tenantId);
        $mix = $this->commercial->marketMix(app(AnnualPlanService::class)->current($tenantId, $year), $tenantId, $year, $month);
        $sstOverdue = SstFinding::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('deleted_at')->overdue($today)->count();

        $data = [
            'year' => $year,
            'month' => $month,
            'months' => $months,
            'current' => $months[$month],
            'ytd' => [
                'tons' => $ytdTons,
                'kwh' => $sum('kwh'),
                'kwh_per_ton' => $ytdTons > 0 ? $sum('kwh') / $ytdTons : null,
                'oil' => $sum('oil'),
                'invoiced' => $sum('invoiced'),
                'personnel' => $sum('personnel'),
                'maintenance' => $sum('maintenance'),
                'maintenance_budget' => $sum('maintenance_budget'),
                'cost' => $ytdCost,
                'cost_per_ton' => $ytdTons > 0 ? $ytdCost / $ytdTons : null,
            ],
            'personnel_areas' => collect($personnelMonth['areas'] ?? [])
                ->map(fn (array $area): array => ['label' => $area['label'], 'color' => $area['color'], 'people' => $area['people'], 'total' => $area['total']])
                ->sortByDesc('total')->values()->all(),
            'personnel_concepts' => collect(LaborCostReport::CONCEPTS)
                ->map(fn (string $label, string $key): array => ['label' => $label, 'color' => LaborCostReport::CONCEPT_COLORS[$key], 'total' => (float) ($personnelMonth['totals'][$key] ?? 0)])
                ->values()->all(),
            'personnel_estimated' => (bool) ($personnelMonth['estimated'] ?? false),
            'maintenance_month' => $maintenanceMonth,
            'mix' => $mix,
            'receivable' => round(array_sum(array_column($aging, 'total')), 2),
            'overdue' => round(array_sum(array_column($aging, 'overdue')), 2),
            'sst_open' => SstFinding::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('deleted_at')->open()->count(),
            'sst_overdue' => $sstOverdue,
            'tanks' => $this->tanks->latest($tenantId),
            'management' => $this->management($tenantId, $year, $month, $today),
            'headcount' => Employee::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('deleted_at')->active()->count(),
        ];

        $data['attention'] = $this->attention($data);

        return $data;
    }

    /**
     * Lo comercial del informe de gerencia, recortado a lo que mira el gerente.
     *
     * @return array<string, mixed>
     */
    private function management(string $tenantId, int $year, int $month, CarbonImmutable $today): array
    {
        $report = $this->managementReport->build($tenantId, $year, $month);
        $settings = CommercialSettings::for($tenantId);
        $aging = $report['aging'];
        $buckets = [];

        foreach (['current', 'd30', 'd60', 'd90', 'over90'] as $bucket) {
            $buckets[$bucket] = round(array_sum(array_column($aging, $bucket)), 2);
        }

        // Lo facturado en el año por cliente, aceite y palmiste juntos.
        $invoiced = [];

        foreach ($report['invoicing'] as $row) {
            $invoiced[$row['name']] = round(($invoiced[$row['name']] ?? 0) + $row['ytd_amount'], 2);
        }

        arsort($invoiced);

        $uninvoiced = SalesDispatch::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('status', DispatchStatus::Descargado->value)
            ->whereRaw('coalesce(unloaded_on, loaded_on) <= ?::date', [$today->subDays($settings->uninvoicedAfterDays)->toDateString()]);

        return [
            'plan_label' => $report['planLabel'],
            'has_plan' => $report['hasPlan'],
            'summary' => $report['summary'],
            'customers' => array_slice(array_values($report['products']['cpo']['rows']), 0, 8),
            'oil_projected_months' => $report['products']['cpo']['projected_months'],
            'oil_dispatched_months' => $report['products']['cpo']['dispatched_months'],
            'fruit_plan_months' => $report['fruit_plan_months'],
            'fruit_real_months' => $report['fruit_real_months'],
            'top_invoiced' => array_slice($invoiced, 0, 5, true),
            'aging_buckets' => $buckets,
            'debtors' => array_slice($aging, 0, 5),
            'overdue_invoices' => array_sum(array_map(fn (array $row): int => $row['overdue'] > 0 ? $row['invoices'] : 0, $aging)),
            'oldest_overdue_days' => (int) max([0, ...array_column($aging, 'oldest_days')]),
            'offers_open' => count($report['offers']),
            'offers_open_tons' => round(array_sum(array_column($report['offers'], 'remaining')), 2),
            'offers_ending' => array_values(array_filter($report['offers'], fn (array $offer): bool => $offer['remaining'] <= $settings->lastTruckTons)),
            'uninvoiced_loads' => (clone $uninvoiced)->count(),
            'uninvoiced_tons' => round((float) (clone $uninvoiced)->sum('arrival_weight_tons'), 2),
            'plant' => $report['plant'],
        ];
    }

    /**
     * Lo que está mal, de lo más grave a lo menos: cada aviso dice qué pasa y a dónde ir a
     * mirarlo (`link`, que la página vuelve enlace si quien mira puede abrirlo).
     *
     * @param  array<string, mixed>  $data
     * @return list<array{tone: string, title: string, detail: string, link: string}>
     */
    private function attention(array $data): array
    {
        $m = $data['management'];
        $s = $m['summary'];
        $millones = fn (float $v): string => '$ '.number_format($v / 1_000_000, 0, ',', '.').' M';
        $tn = fn (float $v): string => number_format($v, 0, ',', '.');
        $items = [];

        if ($data['overdue'] > 0) {
            $items[] = ['tone' => 'danger', 'link' => 'overdue',
                'title' => 'Cartera vencida: '.$millones($data['overdue']),
                'detail' => $m['overdue_invoices'].' facturas pasaron su plazo de pago; la más atrasada lleva '.$m['oldest_overdue_days'].' días.'];
        }

        if ($data['sst_overdue'] > 0) {
            $items[] = ['tone' => 'danger', 'link' => 'sst',
                'title' => $data['sst_overdue'].' hallazgos de SST vencidos',
                'detail' => 'Se pasaron del plazo que tenían para corregirse.'];
        }

        if ($m['has_plan'] && $s['oil_ytd_ratio'] !== null && $s['oil_ytd_ratio'] < 0.9) {
            $items[] = ['tone' => 'warning', 'link' => 'plan',
                'title' => 'Ventas de aceite al '.$tn($s['oil_ytd_ratio'] * 100).' % del plan',
                'detail' => 'En el año van '.$tn($s['oil_ytd_dispatched']).' tn de '.$tn($s['oil_ytd_projected']).' proyectadas ('.$m['plan_label'].').'];
        }

        if ($m['has_plan'] && $s['fruit_ytd_ratio'] !== null && $s['fruit_ytd_ratio'] < 0.9) {
            $items[] = ['tone' => 'warning', 'link' => 'fruit',
                'title' => 'Fruta al '.$tn($s['fruit_ytd_ratio'] * 100).' % de lo proyectado',
                'detail' => 'En el año han llegado '.$tn($s['fruit_ytd_received']).' tn de '.$tn($s['fruit_ytd_projected']).'.'];
        }

        if ($m['uninvoiced_loads'] > 0) {
            $items[] = ['tone' => 'warning', 'link' => 'uninvoiced',
                'title' => $m['uninvoiced_loads'].' cargues recibidos sin facturar',
                'detail' => number_format($m['uninvoiced_tons'], 1, ',', '.').' tn que el cliente ya recibió y todavía no se le cobran.'];
        }

        $budget = $data['maintenance_month']['budget'] ?? null;

        if ($budget !== null && $budget > 0 && ($data['current']['maintenance'] ?? 0) > $budget) {
            $items[] = ['tone' => 'warning', 'link' => 'maintenance',
                'title' => 'Mantenimiento por encima del presupuesto',
                'detail' => 'Van '.$millones((float) $data['current']['maintenance']).' de '.$millones((float) $budget).' presupuestados en el mes.'];
        }

        if ($m['offers_ending'] !== []) {
            $items[] = ['tone' => 'warning', 'link' => 'offers',
                'title' => count($m['offers_ending']).' ofertas a punto de agotarse',
                'detail' => 'Les queda un cargue o menos: '.self::firstFew(array_map(fn (array $o): string => $o['customer'].' '.$o['number'], $m['offers_ending'])).'.'];
        }

        if ($data['tanks'] !== null && $data['tanks']['stale']) {
            $items[] = ['tone' => 'warning', 'link' => 'tanks',
                'title' => 'Tanques sin medir',
                'detail' => 'La última medición es del '.$data['tanks']['date']->format('d/m/Y').': el aceite disponible no se sabe.'];
        }

        return $items;
    }

    /**
     * «A, B, C y 4 más»: un aviso se lee de un vistazo.
     *
     * @param  list<string>  $names
     */
    private static function firstFew(array $names, int $shown = 3): string
    {
        $rest = count($names) - $shown;

        return implode(', ', array_slice($names, 0, $shown)).($rest > 0 ? " y {$rest} más" : '');
    }

    /**
     * El costo de personal de un mes, hasta hoy si es el mes en curso. Los meses cerrados
     * se guardan unas horas: recalcularlos en cada visita reconstruye la asistencia de
     * todos los trabajadores, doce veces.
     */
    private function personnel(Tenant $tenant, CarbonImmutable $start, CarbonImmutable $today): array
    {
        $end = $start->endOfMonth()->startOfDay();
        $isOpen = $end->greaterThanOrEqualTo($today);
        $to = $isOpen ? $today : $end;

        return Cache::remember(
            "direccion:personal:{$tenant->getKey()}:{$start->format('Y-m')}:{$to->toDateString()}",
            $isOpen ? now()->addMinutes(10) : now()->addHours(6),
            // Solo los totales: el detalle por persona no sale de aquí ni se guarda.
            fn (): array => collect($this->labor->forRange($tenant, $start, $to))->only(['areas', 'totals', 'estimated'])->all(),
        );
    }

    /**
     * El costo de mantenimiento de cada mes del año, sumadas las plantas.
     *
     * @param  Collection<int, Plant>  $plants
     * @return array<int, array{total: float, budget: ?float, labor: float, parts: float, consumables: float, external: float, work_orders: int}>
     */
    private function maintenanceOfYear(string $tenantId, Collection $plants, int $year): array
    {
        $empty = ['total' => 0.0, 'budget' => null, 'labor' => 0.0, 'parts' => 0.0, 'consumables' => 0.0, 'external' => 0.0, 'work_orders' => 0];
        $months = array_fill(1, 12, $empty);

        foreach ($plants as $plant) {
            foreach ($this->maintenance->monthlyReports($tenantId, $plant->id, $year, 1, 12) as $report) {
                $total = &$months[$report['month']];

                foreach (['total', 'labor', 'parts', 'consumables', 'external'] as $key) {
                    $total[$key] = round($total[$key] + $report[$key], 2);
                }

                $total['work_orders'] += $report['work_order_count'];
                $total['budget'] = $report['budget'] === null ? $total['budget'] : round(($total['budget'] ?? 0) + $report['budget'], 2);
                unset($total);
            }
        }

        return $months;
    }
}
