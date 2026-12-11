<?php

namespace App\Filament\Widgets\Commercial;

use App\Domain\Commercial\Enums\CommercialProduct;
use App\Models\KernelTollLoad;
use App\Models\SalesDispatch;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/**
 * El «Resumen mensual» de la hoja «Almendra y PKO (Maquila)» del Excel de la Directora
 * (2026-12-11): mes a mes, el palmiste despachado (por peso de llegada), la torta que
 * devolvió la maquila y su aceite estimado, que es una cifra interna y no una venta.
 * Todo por la fecha de cargue, como el Excel.
 */
class KernelMonthlySummary extends Widget
{
    protected string $view = 'filament.widgets.commercial.kernel-monthly-summary';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    public ?int $year = null;

    public function mount(): void
    {
        $this->year ??= CarbonImmutable::parse(SalesDispatch::today())->year;
    }

    /** @return list<int> */
    public function years(): array
    {
        $first = SalesDispatch::query()->where('product', CommercialProduct::Pko->value)->min('loaded_on')
            ?? KernelTollLoad::query()->min('loaded_on');
        $current = CarbonImmutable::parse(SalesDispatch::today())->year;
        $from = $first === null ? $current : min($current, CarbonImmutable::parse($first)->year);

        return range($current, $from);
    }

    /**
     * @return list<array{label: string, hint: ?string, months: array<int, float>, total: float}>
     */
    public function rows(): array
    {
        $year = (int) $this->year;
        $range = [CarbonImmutable::create($year)->startOfYear()->toDateString(), CarbonImmutable::create($year)->endOfYear()->toDateString()];

        $pko = SalesDispatch::query()
            ->where('product', CommercialProduct::Pko->value)
            ->whereBetween('loaded_on', $range)
            ->get(['loaded_on', 'arrival_weight_tons']);
        $loads = KernelTollLoad::query()
            ->whereBetween('loaded_on', $range)
            ->get(['loaded_on', 'cake_kg', 'oil_kg']);

        return [
            $this->row('Palmiste (PKO) despachado', 'Por peso de llegada', $pko, fn (SalesDispatch $dispatch): float => (float) $dispatch->arrival_weight_tons),
            $this->row('Torta producida', 'Lo que devolvió la maquila', $loads, fn (KernelTollLoad $load): float => ($load->cake_kg ?? 0) / 1000),
            $this->row('Aceite estimado en maquila', 'Cifra interna: no es una venta', $loads, fn (KernelTollLoad $load): float => ($load->oil_kg ?? 0) / 1000),
        ];
    }

    /**
     * @param  Collection<int, SalesDispatch|KernelTollLoad>  $records
     * @return array{label: string, hint: ?string, months: array<int, float>, total: float}
     */
    private function row(string $label, ?string $hint, Collection $records, callable $tons): array
    {
        $months = array_fill(1, 12, 0.0);

        foreach ($records as $record) {
            $months[$record->loaded_on->month] += $tons($record);
        }

        $months = array_map(fn (float $value): float => round($value, 3), $months);

        return ['label' => $label, 'hint' => $hint, 'months' => $months, 'total' => round(array_sum($months), 3)];
    }
}
