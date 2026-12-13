<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Una medición del servidor: cuánto disco, memoria y procesador usaba, y en qué. De la
 * plataforma, no de una empresa.
 */
#[Fillable([
    'measured_at',
    'interval_seconds',
    'cpu_percent',
    'cpu_seconds',
    'memory_total',
    'memory_used',
    'disk_total',
    'disk_used',
    'disk_breakdown',
    'services',
    'counters',
])]
class ServerSample extends Model
{
    use HasFactory, HasUuids;

    public $timestamps = false;

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    public static function latestSample(): ?self
    {
        return self::query()->orderByDesc('measured_at')->first();
    }

    protected function casts(): array
    {
        return [
            'measured_at' => 'immutable_datetime',
            'cpu_percent' => 'float',
            'cpu_seconds' => 'float',
            'memory_total' => 'integer',
            'memory_used' => 'integer',
            'disk_total' => 'integer',
            'disk_used' => 'integer',
            'disk_breakdown' => 'array',
            'services' => 'array',
            'counters' => 'array',
        ];
    }
}
