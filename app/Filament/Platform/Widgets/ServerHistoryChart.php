<?php

namespace App\Filament\Platform\Widgets;

use App\Domain\Platform\Enums\UsagePeriod;
use App\Domain\Platform\Services\ServerUsageReport;
use App\Filament\Widgets\Concerns\DiceCuandoNoHayDatos;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\Reactive;

/**
 * Disco, memoria y procesador en el tiempo. Los tres en porcentaje de lo que hay, para que
 * quepan en un mismo eje y el 100 sea el tope de todos.
 */
class ServerHistoryChart extends ChartWidget
{
    use DiceCuandoNoHayDatos;

    /** Azul, naranja y morado: se distinguen entre sí también con daltonismo, en claro y en oscuro. */
    private const SERIES = [
        'disk' => ['Disco', '#2a78d6'],
        'memory' => ['Memoria', '#e0790b'],
        'cpu' => ['Procesador', '#8b5cf6'],
    ];

    protected ?string $heading = 'Cómo ha venido el servidor';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '300px';

    #[Reactive]
    public string $period = UsagePeriod::Week->value;

    public function getDescription(): ?string
    {
        return 'Porcentaje usado de lo que tiene. Cada punto es el promedio de '.match ($this->usagePeriod()->bucket()) {
            'minute' => 'quince minutos.',
            'hour' => 'una hora.',
            default => 'un día.',
        };
    }

    protected function mensajeSinDatos(): string
    {
        return 'Todavía no hay mediciones en este período. Se toma una cada quince minutos.';
    }

    protected function getData(): array
    {
        $period = $this->usagePeriod();
        $history = app(ServerUsageReport::class)->history($period);

        return [
            'datasets' => collect(self::SERIES)
                ->map(fn (array $serie, string $key): array => [
                    'label' => $serie[0],
                    'data' => $history->pluck($key)->all(),
                    'borderColor' => $serie[1],
                    'backgroundColor' => $serie[1],
                    'borderWidth' => 2,
                    // Con un solo punto no hay línea que dibujar: sin marcador no se vería nada.
                    'pointRadius' => $history->count() > 1 ? 0 : 4,
                    'pointHoverRadius' => 5,
                    'pointHitRadius' => 12,
                    'fill' => false,
                ])
                ->values()
                ->all(),
            'labels' => $history
                ->map(fn (object $point): string => $point->moment->locale('es')->translatedFormat($period->labelFormat()))
                ->all(),
        ];
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(<<<'JS'
            {
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    datalabels: { display: false },
                    legend: { display: true, position: 'bottom', labels: { boxWidth: 12, boxHeight: 2 } },
                    tooltip: {
                        callbacks: {
                            label: (ctx) => ' ' + ctx.dataset.label + ': ' + Number(ctx.parsed.y).toLocaleString('es-CO', { maximumFractionDigits: 1 }) + ' %',
                        },
                    },
                },
                scales: {
                    x: { grid: { display: false }, ticks: { maxTicksLimit: 8, maxRotation: 0 } },
                    y: { min: 0, max: 100, ticks: { stepSize: 25, callback: (v) => v + ' %' } },
                },
            }
        JS);
    }

    protected function getType(): string
    {
        return 'line';
    }

    private function usagePeriod(): UsagePeriod
    {
        return UsagePeriod::tryFrom($this->period) ?? UsagePeriod::Week;
    }
}
