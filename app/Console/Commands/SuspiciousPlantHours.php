<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Antes del 2026-12-13 los formularios proponían la hora del servidor, cinco horas por delante
 * de la planta, y quien no la cambiaba la guardaba así. Un paro o una lectura no pueden ser
 * posteriores al momento en que se anotaron: los que lo son quedaron con esa hora.
 *
 * Solo consulta: no cambia nada. No detecta lo anotado más de cinco horas después de ocurrido.
 */
#[Signature('plant:suspicious-hours {--tenant= : Slug de la empresa; por omisión, todas}')]
#[Description('Lista los registros cuya hora quedó por delante del reloj de la planta al anotarlos')]
class SuspiciousPlantHours extends Command
{
    /**
     * Tabla, columna, momento en que se anotó y cómo se llama en pantalla.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private const SOURCES = [
        ['equipment_downtime_events', 'started_at', 'created_at', 'Paros: inicio'],
        ['equipment_downtime_events', 'ended_at', 'updated_at', 'Paros: fin'],
        ['equipment_meter_readings', 'recorded_at', 'created_at', 'Lecturas de horómetro'],
        ['work_order_time_logs', 'started_at', 'created_at', 'Tiempos de OT: inicio'],
        ['work_order_time_logs', 'ended_at', 'updated_at', 'Tiempos de OT: fin'],
        ['work_permits', 'valid_from', 'created_at', 'Permisos: vigente desde'],
        ['maintenance_schedules', 'last_completed_at', 'updated_at', 'Planes: última ejecución'],
    ];

    public function handle(): int
    {
        $tenants = Tenant::withoutGlobalScopes()
            ->when($this->option('tenant'), fn ($query, $slug) => $query->where('slug', $slug))
            ->orderBy('name')
            ->get();

        if ($tenants->isEmpty()) {
            $this->error('No encontré esa empresa. Pásela con --tenant=<slug>.');

            return self::FAILURE;
        }

        foreach ($tenants as $tenant) {
            $this->info($tenant->name);

            foreach (self::SOURCES as [$table, $column, $notedAt, $label]) {
                $rows = $this->suspicious($tenant, $table, $column, $notedAt);

                $this->line("  {$label}: {$rows->count()}");

                if ($rows->isNotEmpty()) {
                    $this->table(['Registro', 'Hora guardada', 'Se anotó a las', 'Sería'], $rows->map(fn (object $row): array => [
                        $row->id,
                        $this->format($row->typed),
                        $this->format($row->noted),
                        CarbonImmutable::parse($row->typed, 'UTC')->setTimezone($tenant->plantTimezone())->format('d/m/Y H:i'),
                    ])->all());
                }
            }
        }

        return self::SUCCESS;
    }

    /**
     * Las 12:00 y las 00:00 exactas las pone la cuadrícula al guardar solo el día.
     *
     * @return Collection<int, object>
     */
    private function suspicious(Tenant $tenant, string $table, string $column, string $notedAt): Collection
    {
        $typed = "({$column} at time zone 'UTC')";
        $noted = "({$notedAt} at time zone ?)";
        $timezone = $tenant->plantTimezone();

        return DB::table($table)
            ->selectRaw("id, {$typed} as typed, {$noted} as noted", [$timezone])
            ->where('tenant_id', $tenant->id)
            ->whereRaw("{$typed} > {$noted} + interval '1 minute'", [$timezone])
            // Un permiso sí puede empezar más tarde; solo se señala el que quedó con la hora propuesta.
            ->when($column === 'valid_from', fn ($query) => $query->whereRaw("abs(extract(epoch from {$column} - {$notedAt})) < 900"))
            ->whereRaw("{$typed}::time not in ('12:00', '00:00')")
            ->orderBy($column)
            ->get();
    }

    private function format(string $moment): string
    {
        return CarbonImmutable::parse($moment)->format('d/m/Y H:i');
    }
}
