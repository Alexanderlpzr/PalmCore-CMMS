<?php

namespace App\Filament\Widgets\Executive;

use App\Filament\Widgets\Concerns\DiceCuandoNoHayDatos;
use App\Support\FrondaPalette;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\Reactive;

/**
 * Lo real de cada mes en barras contra lo proyectado en línea: el aceite despachado contra
 * el plan de ventas, la fruta que llegó contra la proyectada. No consulta nada: la página
 * le pasa las cifras que ya calculó, así cuadra con sus tarjetas.
 */
class PlanVsRealChart extends ChartWidget
{
    use DiceCuandoNoHayDatos;

    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected ?string $pollingInterval = null;

    protected ?string $maxHeight = '280px';

    public string $chartHeading = '';

    #[Reactive]
    public ?string $chartDescription = null;

    /** @var list<string> */
    #[Reactive]
    public array $labels = [];

    /** @var list<float|null> */
    #[Reactive]
    public array $real = [];

    /** @var list<float|null> */
    #[Reactive]
    public array $plan = [];

    public string $realLabel = 'Real';

    public string $planLabel = 'Proyectado';

    public function getHeading(): string
    {
        return $this->chartHeading;
    }

    public function getDescription(): ?string
    {
        return $this->chartDescription;
    }

    protected function getData(): array
    {
        return [
            'datasets' => [
                [
                    'type' => 'line',
                    'label' => $this->planLabel,
                    'data' => $this->plan,
                    'borderColor' => FrondaPalette::LogoPetrol,
                    'backgroundColor' => FrondaPalette::LogoPetrol,
                    'borderDash' => [6, 4],
                    'pointRadius' => 3,
                    'tension' => 0.25,
                    'order' => 0,
                ],
                [
                    'type' => 'bar',
                    'label' => $this->realLabel,
                    'data' => $this->real,
                    'backgroundColor' => FrondaPalette::LogoGreen,
                    'borderRadius' => 3,
                    'order' => 1,
                ],
            ],
            'labels' => $this->labels,
        ];
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(<<<'JS'
            {
                plugins: {
                    datalabels: { display: false },
                    legend: { display: true, position: 'bottom', labels: { boxWidth: 12 } },
                    tooltip: {
                        callbacks: {
                            label: (ctx) => ' ' + ctx.dataset.label + ': ' + Math.round(Number(ctx.parsed.y) || 0).toLocaleString('es-CO') + ' tn',
                        },
                    },
                },
                scales: {
                    y: { beginAtZero: true, ticks: { callback: (v) => Number(v).toLocaleString('es-CO') } },
                },
            }
        JS);
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
