<?php

namespace App\Domain\Platform\Services;

use App\Domain\Platform\Enums\DiskCategory;
use App\Domain\Platform\Enums\UsagePeriod;
use App\Models\ServerSample;
use App\Models\StorageUsage;
use App\Models\Tenant;
use App\Models\UserActivity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;

/** Lo que se cuenta en la página del servidor, a partir de las mediciones guardadas. */
class ServerUsageReport
{
    private const FORECAST_DAYS = 30;

    /** Con menos historia, una limpieza o un despliegue parecen una tendencia. */
    private const FORECAST_MIN_DAYS = 7;

    /** Crecer menos que esto al día es estar quieto: tardaría años en notarse. */
    private const FORECAST_MIN_GROWTH = 5 * 1024 ** 2;

    /** @return list<array{category: DiskCategory, bytes: int, percent: float}> de mayor a menor */
    public function disk(ServerSample $sample): array
    {
        return collect($sample->disk_breakdown)
            ->map(fn (int $bytes, string $category): array => [
                'category' => DiskCategory::from($category),
                'bytes' => $bytes,
                'percent' => $sample->disk_used > 0 ? $bytes / $sample->disk_used * 100 : 0.0,
            ])
            ->sortByDesc('bytes')
            ->values()
            ->all();
    }

    /**
     * En qué trabajó el procesador. Las personas se miden solicitud por solicitud; el resto
     * sale de restar, y por eso todo suma lo que de verdad trabajó la máquina.
     *
     * @return array{busy_percent: ?float, seconds: float, rows: list<array{label: string, description: string, seconds: float, percent: float}>}
     */
    public function cpu(UsagePeriod $period): array
    {
        $samples = ServerSample::query()->where('measured_at', '>=', $period->start()->utc());
        $total = (float) (clone $samples)->sum('cpu_seconds');
        $observed = (int) (clone $samples)->whereNotNull('cpu_seconds')->sum('interval_seconds');

        $services = (clone $samples)
            ->toBase()
            ->crossJoin(new Expression('lateral jsonb_each(case when jsonb_typeof(services) = \'object\' then services else \'{}\'::jsonb end) as service(name, detail)'))
            ->groupBy('service.name')
            ->selectRaw("service.name, sum((service.detail->>'cpu_seconds')::numeric) as seconds")
            ->pluck('seconds', 'name')
            ->map(fn (mixed $seconds): float => (float) $seconds);

        $people = UserActivity::query()->where('date', '>=', $period->start()->toDateString())->sum('cpu_ms') / 1000;

        $rows = [[
            'label' => 'Personas usando la plataforma',
            'description' => 'Abrir pantallas, guardar, filtrar y descargar, en la web y en la aplicación móvil.',
            'seconds' => $people,
        ]];

        // Sin el informe del servidor no se sabe qué trabajó cada servicio: se dice junto.
        if ($services->isNotEmpty()) {
            $rows[] = [
                'label' => 'Tareas en segundo plano',
                'description' => 'Alertas, preventivos, cierres, copias de seguridad y avisos.',
                'seconds' => max(0, $services->get('app', 0.0) - $people),
            ];
            $rows[] = [
                'label' => 'Base de datos',
                'description' => 'Buscar y guardar lo que piden las pantallas y las tareas.',
                'seconds' => $services->get('postgres', 0.0),
            ];
            $rows[] = [
                'label' => 'Caché y entrada web',
                'description' => 'Redis y el servidor que recibe las visitas.',
                'seconds' => $services->get('redis', 0.0) + $services->get('caddy', 0.0),
            ];
        }

        $rows[] = [
            'label' => $services->isNotEmpty() ? 'Despliegues y sistema operativo' : 'Todo lo demás',
            'description' => $services->isNotEmpty() ? 'Publicar versiones nuevas y lo propio de Linux.' : 'La base de datos, las tareas de fondo, los despliegues y Linux.',
            'seconds' => max(0, $total - array_sum(array_column($rows, 'seconds'))),
        ];

        $sum = array_sum(array_column($rows, 'seconds'));

        return [
            'busy_percent' => $observed > 0 ? $this->averageCpu($samples) : null,
            'seconds' => $total,
            'rows' => collect($rows)
                ->map(fn (array $row): array => $row + ['percent' => $sum > 0 ? $row['seconds'] / $sum * 100 : 0.0])
                ->sortByDesc('seconds')
                ->values()
                ->all(),
        ];
    }

    /** @return list<array{label: string, bytes: int, percent: float}> */
    public function memory(ServerSample $sample): array
    {
        if ($sample->memory_total === null) {
            return [];
        }

        $names = [
            'app' => 'La aplicación y sus tareas de fondo',
            'postgres' => 'Base de datos',
            'redis' => 'Caché (Redis)',
            'caddy' => 'Entrada web',
        ];

        $rows = collect($sample->services)
            ->map(fn (array $service, string $name): array => [
                'label' => $names[$name] ?? $name,
                'bytes' => (int) $service['memory_bytes'],
            ])
            ->sortByDesc('bytes')
            ->values();

        $rows->push([
            'label' => $rows->isEmpty() ? 'En uso' : 'Sistema operativo y otros',
            'bytes' => max(0, $sample->memory_used - $rows->sum('bytes')),
        ]);

        return $rows
            ->map(fn (array $row): array => $row + ['percent' => $row['bytes'] / $sample->memory_total * 100])
            ->all();
    }

    /**
     * El historial, ya agrupado para la gráfica.
     *
     * @return Collection<int, object{moment: CarbonImmutable, disk: ?float, memory: ?float, cpu: ?float}>
     */
    public function history(UsagePeriod $period): Collection
    {
        $bucket = "date_trunc('{$period->bucket()}', measured_at at time zone 'UTC' at time zone '".UsagePeriod::TIMEZONE."')";

        return ServerSample::query()
            ->toBase()
            ->where('measured_at', '>=', $period->start()->utc())
            ->groupByRaw($bucket)
            ->orderByRaw($bucket)
            ->selectRaw("{$bucket} as moment")
            ->selectRaw('avg(disk_used * 100.0 / nullif(disk_total, 0)) as disk')
            ->selectRaw('avg(memory_used * 100.0 / nullif(memory_total, 0)) as memory')
            ->selectRaw('avg(cpu_percent) as cpu')
            ->get()
            ->map(fn (object $row): object => (object) [
                'moment' => CarbonImmutable::parse($row->moment, UsagePeriod::TIMEZONE),
                'disk' => $row->disk === null ? null : round((float) $row->disk, 1),
                'memory' => $row->memory === null ? null : round((float) $row->memory, 1),
                'cpu' => $row->cpu === null ? null : round((float) $row->cpu, 1),
            ]);
    }

    /**
     * A este paso, en cuántos días se llena el disco. Traza la recta que mejor sigue el
     * último mes; nulo si todavía no hay historia para decirlo.
     *
     * Sin la caché de los despliegues: sube con cada versión y a los siete días se limpia
     * sola, así que una semana de mucho publicar parecería un disco a punto de llenarse.
     *
     * @return array{days: ?int, growth_per_day: int}|null `days` nulo: no está creciendo
     */
    public function forecast(): ?array
    {
        $days = ServerSample::query()
            ->toBase()
            ->where('measured_at', '>=', now()->subDays(self::FORECAST_DAYS))
            ->whereNotNull('disk_used')
            ->whereRaw('jsonb_exists(disk_breakdown, ?)', [DiskCategory::DeployCache->value])
            ->groupByRaw('measured_at::date')
            ->orderByRaw('measured_at::date')
            ->selectRaw(
                'measured_at::date as day, avg(disk_used - (disk_breakdown->>?)::bigint) as used, avg(disk_total - disk_used) as free',
                [DiskCategory::DeployCache->value],
            )
            ->get();

        if ($days->count() < 2 || CarbonImmutable::parse($days->first()->day)->diffInDays($days->last()->day) < self::FORECAST_MIN_DAYS) {
            return null;
        }

        $points = $days->map(fn (object $row): array => [
            (int) CarbonImmutable::parse($days->first()->day)->diffInDays($row->day),
            (float) $row->used,
        ]);
        $meanX = $points->avg(0);
        $meanY = $points->avg(1);
        $slope = $points->sum(fn (array $p): float => ($p[0] - $meanX) * ($p[1] - $meanY))
            / $points->sum(fn (array $p): float => ($p[0] - $meanX) ** 2);

        if ($slope < self::FORECAST_MIN_GROWTH) {
            return ['days' => null, 'growth_per_day' => (int) $slope];
        }

        return [
            'days' => (int) floor(max(0, (float) $days->last()->free) / $slope),
            'growth_per_day' => (int) $slope,
        ];
    }

    /**
     * Lo que ocupa y lo que le pide al servidor cada empresa. La fila sin empresa es la
     * plataforma: el superadministrador fuera de una extractora y los archivos de todos.
     *
     * @return list<array{name: string, bytes: int, files: int, cpu_seconds: float, requests: int, people: int}>
     */
    public function companies(UsagePeriod $period): array
    {
        $storage = StorageUsage::query()->toBase()
            ->groupBy('tenant_id')
            ->selectRaw('tenant_id, sum(bytes) as bytes, sum(files) as files')
            ->get()
            ->keyBy(fn (object $row): string => (string) $row->tenant_id);

        $activity = UserActivity::query()->toBase()
            ->where('date', '>=', $period->start()->toDateString())
            ->groupBy('tenant_id')
            ->selectRaw('tenant_id, sum(cpu_ms) as cpu_ms, sum(requests) as requests, count(distinct user_id) as people')
            ->get()
            ->keyBy(fn (object $row): string => (string) $row->tenant_id);

        $names = Tenant::withTrashed()->pluck('name', 'id');

        return $storage->keys()->concat($activity->keys())->unique()
            ->map(fn (string $id): array => [
                'name' => $id === '' ? 'Plataforma, sin empresa' : ($names[$id] ?? 'Empresa eliminada'),
                'bytes' => (int) ($storage[$id]->bytes ?? 0),
                'files' => (int) ($storage[$id]->files ?? 0),
                'cpu_seconds' => ($activity[$id]->cpu_ms ?? 0) / 1000,
                'requests' => (int) ($activity[$id]->requests ?? 0),
                'people' => (int) ($activity[$id]->people ?? 0),
            ])
            ->sortByDesc(fn (array $row): array => [$row['cpu_seconds'], $row['bytes']])
            ->values()
            ->all();
    }

    /** @return list<array{kind: string, bytes: int, files: int, percent: float}> */
    public function fileKinds(): array
    {
        $rows = StorageUsage::query()->toBase()
            ->groupBy('kind')
            ->selectRaw('kind, sum(bytes) as bytes, sum(files) as files')
            ->orderByRaw('sum(bytes) desc')
            ->get();

        return $rows
            ->map(fn (object $row): array => [
                'kind' => $row->kind,
                'bytes' => (int) $row->bytes,
                'files' => (int) $row->files,
                'percent' => $rows->sum('bytes') > 0 ? $row->bytes / $rows->sum('bytes') * 100 : 0.0,
            ])
            ->all();
    }

    /**
     * El promedio pesado por lo que duró cada intervalo: después de un reinicio hay uno de
     * un minuto, y no puede valer lo mismo que uno de quince.
     *
     * @param  Builder<ServerSample>  $samples
     */
    private function averageCpu(Builder $samples): ?float
    {
        $average = (clone $samples)->toBase()
            ->whereNotNull('cpu_percent')
            ->selectRaw('sum(cpu_percent * interval_seconds) / nullif(sum(interval_seconds), 0) as average')
            ->value('average');

        return $average === null ? null : (float) $average;
    }
}
