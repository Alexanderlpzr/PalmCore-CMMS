<?php

namespace Database\Factories;

use App\Models\ServerSample;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServerSample>
 */
class ServerSampleFactory extends Factory
{
    /**
     * Un servidor como el de producción: 48 GB de disco, 2 GB de memoria, quince minutos.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'measured_at' => now(),
            'interval_seconds' => 900,
            'cpu_percent' => 10,
            'cpu_seconds' => 90,
            'memory_total' => 2 * 1024 ** 3,
            'memory_used' => 1024 ** 3,
            'disk_total' => 48 * 1024 ** 3,
            'disk_used' => 20 * 1024 ** 3,
            'disk_breakdown' => [],
            'services' => [],
            'counters' => [],
        ];
    }
}
