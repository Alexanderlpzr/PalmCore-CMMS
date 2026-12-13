<?php

namespace App\Domain\Platform\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Lo que se le puede preguntar al servidor, sin interpretar nada.
 *
 * La aplicación vive en un contenedor: desde adentro ve el disco, la memoria y el
 * procesador de la máquina entera, pero no a los demás contenedores ni la caché de los
 * despliegues. Eso lo mide un programa aparte (deploy/scripts/medir-servidor.sh) que deja
 * su informe en un archivo, y aquí se lee.
 *
 * Darle a la aplicación acceso a Docker habría sido más corto, y también la llave de toda
 * la máquina a quien lograra entrar en ella.
 *
 * Lo que no se puede leer vuelve nulo: en Windows no existe /proc, y un cero diría que el
 * servidor está en reposo.
 */
class ServerProbe
{
    public const REPORT_PATH = 'platform-server/host.json';

    /** El programa mide cada quince minutos: con dos faltas seguidas, su informe ya no vale. */
    private const REPORT_STALE_MINUTES = 40;

    /** @return array{total: int, used: int}|null */
    public function disk(): ?array
    {
        $total = @disk_total_space(storage_path());
        $free = @disk_free_space(storage_path());

        return $total && $free !== false
            ? ['total' => (int) $total, 'used' => (int) ($total - $free)]
            : null;
    }

    /** @return array{total: int, used: int}|null */
    public function memory(): ?array
    {
        $info = $this->read('/proc/meminfo');

        if ($info === null
            || ! preg_match('/^MemTotal:\s+(\d+) kB/m', $info, $total)
            || ! preg_match('/^MemAvailable:\s+(\d+) kB/m', $info, $available)) {
            return null;
        }

        return [
            'total' => (int) $total[1] * 1024,
            'used' => ((int) $total[1] - (int) $available[1]) * 1024,
        ];
    }

    /**
     * El reloj del procesador desde que encendió, en segundos: cuánto trabajó y cuánto pasó.
     * Solo sirve comparado con una lectura anterior.
     *
     * @return array{busy: float, total: float}|null
     */
    public function cpu(): ?array
    {
        $stat = $this->read('/proc/stat');

        if ($stat === null || ! preg_match('/^cpu\s+([\d ]+)/', $stat, $match)) {
            return null;
        }

        // user nice system idle iowait irq softirq steal. Linux cuenta en centésimas.
        $ticks = array_pad(array_map(intval(...), explode(' ', trim($match[1]))), 8, 0);
        [$user, $nice, $system, $idle, $iowait, $irq, $softirq, $steal] = $ticks;
        $busy = $user + $nice + $system + $irq + $softirq;

        return ['busy' => $busy / 100, 'total' => ($busy + $idle + $iowait + $steal) / 100];
    }

    public function databaseSize(): int
    {
        return (int) DB::scalar('select pg_database_size(current_database())');
    }

    /** Todo lo que pesa una carpeta, con lo que tenga adentro. */
    public function directorySize(string $path): int
    {
        if (! is_dir($path)) {
            return 0;
        }

        $size = 0;

        try {
            foreach (new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            ) as $file) {
                // Las pantallas preparadas y los temporales se borran mientras se cuentan.
                $size += $file->isFile() ? (int) @filesize($file->getPathname()) : 0;
            }
        } catch (Throwable) {
            return $size;
        }

        return $size;
    }

    /**
     * El último informe del programa que mide desde afuera, o nulo si no hay o ya es viejo.
     *
     * @return array{
     *     measured_at: int,
     *     images_bytes: int,
     *     build_cache_bytes: int,
     *     log_bytes: int,
     *     containers: array<string, array{id: string, cpu_seconds: float, memory_bytes: int}>,
     * }|null
     */
    public function hostReport(): ?array
    {
        $report = json_decode((string) Storage::disk('local')->get(self::REPORT_PATH), true);

        if (! is_array($report)
            || (int) ($report['measured_at'] ?? 0) < now()->subMinutes(self::REPORT_STALE_MINUTES)->timestamp) {
            return null;
        }

        $docker = collect($report['docker'] ?? [])->keyBy('Type');

        return [
            'measured_at' => (int) $report['measured_at'],
            'images_bytes' => self::parseDockerSize($docker['Images']['Size'] ?? null),
            // Lo recuperable y no el total: el resto son capas que la aplicación instalada
            // comparte con la caché, y ya están contadas en las imágenes.
            'build_cache_bytes' => self::parseDockerSize($docker['Build Cache']['Reclaimable'] ?? null),
            'log_bytes' => (int) ($report['log_bytes'] ?? 0),
            'containers' => collect($report['containers'] ?? [])
                ->map(fn (array $container): array => [
                    'id' => (string) ($container['id'] ?? ''),
                    'cpu_seconds' => (int) ($container['cpu_usec'] ?? 0) / 1_000_000,
                    'memory_bytes' => (int) ($container['memory_bytes'] ?? 0),
                ])
                ->all(),
        ];
    }

    /** «9.979GB» o «0B (0%)», como los escribe Docker: en múltiplos de mil. */
    private static function parseDockerSize(?string $size): int
    {
        if (! preg_match('/^([\d.]+)\s*([kMGT]?)B/', (string) $size, $match)) {
            return 0;
        }

        return (int) round((float) $match[1] * 1000 ** array_search($match[2], ['', 'k', 'M', 'G', 'T'], true));
    }

    private function read(string $path): ?string
    {
        $content = is_readable($path) ? @file_get_contents($path) : false;

        return $content === false ? null : $content;
    }
}
