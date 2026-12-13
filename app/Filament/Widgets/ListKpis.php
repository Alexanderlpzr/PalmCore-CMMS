<?php

namespace App\Filament\Widgets;

use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * La fila de tarjetas que va encima de una lista: lo que dice la tabla en tres o cuatro
 * números y, si ayuda, unas barras pequeñas.
 *
 * Cada tarjeta puede llevar el filtro que la explica: tocarla abre la misma lista con ese
 * filtro puesto, y tocarla otra vez lo quita. Los filtros viajan en la dirección
 * (`?filters[...]`, `?tab=`), igual que cuando se ponen a mano, así que el enlace se puede
 * compartir y el botón de volver funciona.
 */
abstract class ListKpis extends Widget
{
    protected string $view = 'filament.widgets.list-kpis';

    protected int|string|array $columnSpan = 'full';

    /** Va arriba de la tabla: se pinta con la página, sin esperar. */
    protected static bool $isLazy = false;

    /**
     * Las tarjetas. `link` son los parámetros de la lista que aplican su filtro.
     *
     * @return list<array{label: string, value: string|int, detail?: ?string, icon?: ?string, color?: ?string, tone?: string, percent?: float|int|null, link?: array<string, mixed>}>
     */
    abstract protected function kpis(): array;

    /**
     * La dirección de la lista con estos parámetros.
     *
     * @param  array<string, mixed>  $parameters
     */
    abstract protected function listUrl(array $parameters = []): string;

    /**
     * Unas barras pequeñas, apiladas por serie.
     *
     * @return array{title: string, labels: list<string>, series: list<array{label: string, color: string, values: list<float|int>}>}|null
     */
    protected function bars(): ?array
    {
        return null;
    }

    /**
     * Los meses de las barras, del más viejo al actual.
     *
     * @return Collection<int, CarbonImmutable>
     */
    protected function lastMonths(int $count = 6): Collection
    {
        return collect(range($count - 1, 0))
            ->map(fn (int $i): CarbonImmutable => plant_today()->toImmutable()->startOfMonth()->subMonthsNoOverflow($i));
    }

    /**
     * Cuánto hay de cada serie en cada mes, en una sola consulta. Las barras pedían una por
     * serie y por mes: dieciocho en las órdenes, veinticuatro en las paradas.
     *
     * @param  literal-string  $aggregate
     * @param  bool  $isInstant  la columna la pone el servidor (creado, cerrado), no una persona:
     *                           el mes se corta a medianoche de la planta
     * @return array<string, array<string, float>> serie => «2026-07» => valor
     */
    protected function monthlyTotals(Builder $query, string $dateColumn, string $seriesColumn, string $aggregate = 'count(*)', int $months = 6, bool $isInstant = false): array
    {
        $first = $this->lastMonths($months)->first();
        $last = plant_today()->toImmutable()->endOfMonth();
        $period = $isInstant ? "to_char({$dateColumn} at time zone ?, 'YYYY-MM')" : "to_char({$dateColumn}, 'YYYY-MM')";
        $totals = [];

        $rows = $query
            ->whereBetween($dateColumn, $isInstant ? [plant_instant($first), plant_instant($last)] : [$first, $last])
            ->groupByRaw('series, period')
            ->toBase()
            ->selectRaw("{$seriesColumn} as series, {$period} as period, {$aggregate} as value", $isInstant ? [plant_timezone()] : [])
            ->get();

        foreach ($rows as $row) {
            $totals[(string) $row->series][$row->period] = (float) $row->value;
        }

        return $totals;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $current = Arr::dot(array_filter([
            'filters' => request()->query('filters'),
            'tab' => request()->query('tab'),
        ]));

        $tiles = array_map(function (array $kpi) use ($current): array {
            // Una tarjeta que lleva a otra lista (los repuestos desde los almacenes).
            if (isset($kpi['url'])) {
                return $kpi + ['href' => $kpi['url'], 'active' => false];
            }

            $link = $kpi['link'] ?? null;

            if ($link === null) {
                return $kpi + ['href' => null, 'active' => false];
            }

            $wanted = Arr::dot($link);
            $hasFilter = collect($wanted)->keys()->contains(fn (string $key): bool => str_starts_with($key, 'filters.'));
            $active = $hasFilter && collect($wanted)->every(fn ($value, string $key): bool => array_key_exists($key, $current) && (string) $current[$key] === (string) $value);

            // Activa, se toca para quitar el filtro (y se queda en su pestaña).
            $href = $active
                ? $this->listUrl(array_filter(['tab' => $link['tab'] ?? null]))
                : $this->listUrl($link);

            return $kpi + ['href' => $href, 'active' => $active];
        }, $this->kpis());

        return [
            'tiles' => $tiles,
            'bars' => $this->bars(),
        ];
    }
}
