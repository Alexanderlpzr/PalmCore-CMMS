<?php

namespace App\Domain\Platform\Services;

use App\Domain\Platform\Enums\DiskCategory;
use App\Domain\Platform\Enums\UsagePeriod;
use App\Models\ServerSample;
use App\Models\UserActivity;

/**
 * Toma una medición del servidor y la guarda.
 *
 * El procesador no se mira en el instante —a las 10:15 en punto puede estar quieto y haber
 * pasado diez minutos al máximo—: se guarda el contador de la máquina y se resta del de la
 * medición anterior, así que cada fila dice lo que pasó en todo el intervalo.
 */
class ServerMeasurementService
{
    /** Un poco más que el período más largo de la página. */
    private const RETENTION_DAYS = 95;

    public function __construct(
        private readonly ServerProbe $probe,
        private readonly StorageUsageService $storage,
    ) {}

    public function measure(): ServerSample
    {
        $previous = ServerSample::latestSample();
        $disk = $this->probe->disk();
        $memory = $this->probe->memory();
        $cpu = $this->probe->cpu();
        $report = $this->probe->hostReport();
        $work = $this->cpuSince($cpu, $previous?->counters['cpu'] ?? null);

        $sample = ServerSample::query()->create([
            'measured_at' => now(),
            'interval_seconds' => $previous ? (int) $previous->measured_at->diffInSeconds(now()) : null,
            'cpu_percent' => $work['percent'] ?? null,
            'cpu_seconds' => $work['seconds'] ?? null,
            'memory_total' => $memory['total'] ?? null,
            'memory_used' => $memory['used'] ?? null,
            'disk_total' => $disk['total'] ?? null,
            'disk_used' => $disk['used'] ?? null,
            'disk_breakdown' => $this->diskBreakdown($disk['used'] ?? null, $report),
            'services' => $this->services($report, $previous),
            'counters' => [
                'cpu' => $cpu,
                // Sin informe nuevo se conserva el último: la próxima resta parte de ahí, y
                // no se pierde lo que trabajó cada servicio entretanto.
                'containers' => $report['containers'] ?? $previous?->counters['containers'] ?? [],
            ],
        ]);

        $this->prune();

        return $sample;
    }

    /**
     * @param  array{busy: float, total: float}|null  $now
     * @param  array{busy: float, total: float}|null  $before
     * @return array{percent: float, seconds: float}|null
     */
    private function cpuSince(?array $now, ?array $before): ?array
    {
        if ($now === null || $before === null) {
            return null;
        }

        // El contador arranca en cero cuando el servidor se reinicia.
        $restarted = $now['total'] < $before['total'];
        $busy = $restarted ? $now['busy'] : $now['busy'] - $before['busy'];
        $total = $restarted ? $now['total'] : $now['total'] - $before['total'];

        return $total > 0
            ? ['percent' => round(min(100, max(0, $busy) / $total * 100), 2), 'seconds' => round(max(0, $busy), 2)]
            : null;
    }

    /**
     * Lo que trabajó y lo que ocupa en memoria cada servicio.
     *
     * @param  array<string, mixed>|null  $report
     * @return array<string, array{cpu_seconds: float, memory_bytes: int}>
     */
    private function services(?array $report, ?ServerSample $previous): array
    {
        $before = $previous?->counters['containers'] ?? [];

        return collect($report['containers'] ?? [])
            ->map(function (array $container, string $name) use ($before, $previous): array {
                $last = $before[$name] ?? null;

                $seconds = match (true) {
                    $previous === null, $last === null => 0,
                    // Otro contenedor: se publicó una versión nueva y su cuenta empezó de cero.
                    $last['id'] !== $container['id'], $container['cpu_seconds'] < $last['cpu_seconds'] => $container['cpu_seconds'],
                    default => $container['cpu_seconds'] - $last['cpu_seconds'],
                };

                return ['cpu_seconds' => round($seconds, 2), 'memory_bytes' => $container['memory_bytes']];
            })
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $report
     * @return array<string, int>
     */
    private function diskBreakdown(?int $used, ?array $report): array
    {
        $files = $this->storage->measure();

        $breakdown = [
            DiskCategory::UserFiles->value => $files['user_files'],
            DiskCategory::Database->value => $this->probe->databaseSize(),
            DiskCategory::Backups->value => $files['backups'],
            DiskCategory::Logs->value => $this->probe->directorySize(storage_path('logs')) + ($report['log_bytes'] ?? 0),
            DiskCategory::Temporary->value => $files['temporary'] + $this->probe->directorySize(storage_path('framework')),
        ];

        // Sin informe del servidor, lo de afuera queda junto en «otros»: no se inventa un cero.
        if ($report !== null) {
            $breakdown[DiskCategory::Application->value] = $report['images_bytes'];
            $breakdown[DiskCategory::DeployCache->value] = $report['build_cache_bytes'];
        }

        if ($used !== null) {
            $breakdown[DiskCategory::System->value] = max(0, $used - array_sum($breakdown));
        }

        return $breakdown;
    }

    private function prune(): void
    {
        $limit = now()->subDays(self::RETENTION_DAYS);

        ServerSample::query()->where('measured_at', '<', $limit)->delete();
        UserActivity::query()
            ->where('date', '<', $limit->setTimezone(UsagePeriod::TIMEZONE)->toDateString())
            ->delete();
    }
}
