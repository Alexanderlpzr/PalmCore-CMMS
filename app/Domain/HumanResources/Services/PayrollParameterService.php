<?php

namespace App\Domain\HumanResources\Services;

use App\Domain\HumanResources\Enums\PayrollParameter;
use App\Domain\HumanResources\Exceptions\PayrollParameterException;
use App\Models\PayrollParameterVersion;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Responde «cuánto valía este parámetro en esta fecha», que es la única pregunta que la
 * liquidación tiene derecho a hacer.
 *
 * Nunca «cuánto vale hoy». Esa diferencia es todo el módulo: una nómina de enero que se
 * reabre en abril debe seguir liquidando con lo que regía en enero, porque eso es lo que
 * se pagó, lo que se aportó y lo que habría que defender ante una demanda.
 *
 * Escribir un valor nuevo tampoco es un UPDATE. `setValue` cierra el tramo abierto el día
 * anterior y abre uno nuevo, de modo que la serie completa queda como un histórico de
 * precios y ninguna liquidación pasada cambia de resultado.
 */
class PayrollParameterService
{
    /** Memo por petición: la liquidación de 48 empleados pide el mismo divisor 48 veces. */
    private array $cache = [];

    /**
     * Todas las vigencias de cada empresa, leídas una vez: un informe del corte pregunta
     * por cada parámetro en cada día —cientos de veces— y antes cada pregunta era una
     * consulta (unas 500 por informe, la mayor parte de los 4 segundos del tablero).
     *
     * @var array<string, array<string, list<array{from: string, to: ?string, value: float}>>>
     */
    private array $versions = [];

    // ── Lectura ───────────────────────────────────────────────────────────────

    /**
     * El valor que regía en esa fecha.
     *
     * @throws PayrollParameterException cuando no hay vigencia cargada. Falla en vez de
     *                                   asumir un valor por omisión: liquidar con un
     *                                   recargo inventado es peor que no liquidar.
     */
    public function valueOn(PayrollParameter $parameter, CarbonInterface $date, string $tenantId): float
    {
        return $this->lookUp($parameter, $date->toDateString(), $tenantId)
            ?? throw PayrollParameterException::missing($parameter, $date);
    }

    /** El valor que regía ese día, o null si no hay vigencia cargada. */
    private function lookUp(PayrollParameter $parameter, string $day, string $tenantId): ?float
    {
        $known = $this->cache[$tenantId][$parameter->value] ?? [];

        if (array_key_exists($day, $known)) {
            return $known[$day];
        }

        $value = null;

        // La más reciente que rige ese día, como `effectiveOn()` ordenado por la fecha de inicio.
        foreach ($this->versionsOf($tenantId)[$parameter->value] ?? [] as $version) {
            if ($version['from'] <= $day && ($version['to'] === null || $version['to'] >= $day)) {
                $value = (float) $version['value'];

                break;
            }
        }

        return $this->cache[$tenantId][$parameter->value][$day] = $value;
    }

    /**
     * Las vigencias de la empresa por clave, de la más reciente a la más antigua.
     *
     * @return array<string, list<array{from: string, to: ?string, value: float}>>
     */
    private function versionsOf(string $tenantId): array
    {
        return $this->versions[$tenantId] ??= PayrollParameterVersion::query()
            ->forTenant($tenantId)
            ->orderByDesc('effective_from')
            ->get(['key', 'value', 'effective_from', 'effective_to'])
            ->groupBy('key')
            ->map(fn ($rows): array => $rows->map(fn (PayrollParameterVersion $row): array => [
                'from' => $row->effective_from->toDateString(),
                'to' => $row->effective_to?->toDateString(),
                'value' => (float) $row->value,
            ])->values()->all())
            ->all();
    }

    /**
     * El valor vigente, o `$default` si la empresa no lo tiene cargado.
     *
     * Solo para las reglas que se prenden —el corte de horas, la regla del bono—: que
     * falten significa «apagadas», no un recargo inventado. Los parámetros que valoran
     * horas se leen con `valueOn`, que falla.
     */
    public function valueOrDefault(PayrollParameter $parameter, CarbonInterface $date, string $tenantId, float $default = 0.0): float
    {
        return $this->valueOrDefaultOn($parameter, $date->toDateString(), $tenantId, $default);
    }

    /**
     * Lo mismo, con el día ya escrito («2026-10-15»). Para los informes que preguntan miles
     * de veces: armar un objeto de fecha para cada pregunta era lo que más tardaba.
     */
    public function valueOrDefaultOn(PayrollParameter $parameter, string $day, string $tenantId, float $default = 0.0): float
    {
        return $this->lookUp($parameter, $day, $tenantId) ?? $default;
    }

    /** ¿La regla está prendida en esa fecha? */
    public function isOn(PayrollParameter $parameter, CarbonInterface $date, string $tenantId): bool
    {
        return $this->valueOrDefault($parameter, $date, $tenantId) >= 0.5;
    }

    /**
     * Todos los parámetros vigentes en esa fecha, listos para pasar al clasificador de
     * horas y a la liquidación sin volver a consultar.
     *
     * @return array<string, float>
     */
    public function allOn(CarbonInterface $date, string $tenantId): array
    {
        $rows = PayrollParameterVersion::query()
            ->forTenant($tenantId)
            ->effectiveOn($date)
            ->orderBy('effective_from')
            ->get(['key', 'value']);

        return $rows
            ->mapWithKeys(fn (PayrollParameterVersion $row): array => [$row->key => (float) $row->value])
            ->all();
    }

    /** Las claves que aún no tienen vigencia en esa fecha. Lo que hay que cargar antes de liquidar. */
    public function missingOn(CarbonInterface $date, string $tenantId): array
    {
        $present = array_keys($this->allOn($date, $tenantId));

        return array_values(array_diff(
            array_column(PayrollParameter::cases(), 'value'),
            $present,
        ));
    }

    /**
     * Olvida las vigencias leídas. Para quien escribe parámetros dentro de una transacción
     * que luego deshace —el plan de un comando—: si no, lo deshecho seguiría rigiendo en
     * memoria.
     */
    public function forget(): void
    {
        $this->cache = [];
        $this->versions = [];
    }

    // ── Escritura ─────────────────────────────────────────────────────────────

    /**
     * Abre una vigencia nueva y cierra la anterior el día antes.
     *
     * Reescribir la misma fecha de inicio sí es un UPDATE, y es correcto: corregir hoy un
     * número que se cargó mal hoy no altera ninguna nómina, porque todavía no se ha
     * liquidado nada con él. Lo que no se permite es abrir un tramo por detrás de uno que
     * ya existe.
     */
    public function setValue(
        PayrollParameter $parameter,
        float $value,
        CarbonInterface $from,
        string $tenantId,
        ?string $userId = null,
        ?string $notes = null,
    ): PayrollParameterVersion {
        $this->guardRange($parameter, $value);

        return DB::transaction(function () use ($parameter, $value, $from, $tenantId, $userId, $notes) {
            $laterExists = PayrollParameterVersion::query()
                ->forTenant($tenantId)
                ->where('key', $parameter->value)
                ->whereDate('effective_from', '>', $from)
                ->exists();

            if ($laterExists) {
                throw PayrollParameterException::wouldRewriteHistory($parameter, $from);
            }

            $sameDay = PayrollParameterVersion::query()
                ->forTenant($tenantId)
                ->where('key', $parameter->value)
                ->whereDate('effective_from', '=', $from)
                ->first();

            if ($sameDay) {
                $sameDay->update(['value' => $value, 'notes' => $notes, 'created_by' => $userId]);

                $this->cache = [];
                $this->versions = [];

                return $sameDay;
            }

            PayrollParameterVersion::query()
                ->forTenant($tenantId)
                ->where('key', $parameter->value)
                ->open()
                ->update(['effective_to' => $from->copy()->subDay()->toDateString()]);

            $this->cache = [];
            $this->versions = [];

            return PayrollParameterVersion::create([
                'tenant_id' => $tenantId,
                'key' => $parameter->value,
                'value' => $value,
                'effective_from' => $from->toDateString(),
                'effective_to' => null,
                'notes' => $notes,
                'created_by' => $userId,
            ]);
        });
    }

    /**
     * Carga la primera vigencia de todos los parámetros con los valores que hoy aplica el
     * libro de Excel. No pisa lo que ya exista.
     */
    public function seedDefaults(string $tenantId, CarbonInterface $from, ?string $userId = null): int
    {
        $created = 0;

        foreach (PayrollParameter::cases() as $parameter) {
            $exists = PayrollParameterVersion::query()
                ->forTenant($tenantId)
                ->where('key', $parameter->value)
                ->exists();

            if ($exists) {
                continue;
            }

            PayrollParameterVersion::create([
                'tenant_id' => $tenantId,
                'key' => $parameter->value,
                'value' => $parameter->seedValue(),
                'effective_from' => $from->toDateString(),
                'effective_to' => null,
                'notes' => 'Valor inicial tomado del libro de nómina vigente.',
                'created_by' => $userId,
            ]);

            $created++;
        }

        $this->cache = [];
        $this->versions = [];

        return $created;
    }

    // ── Coherencia ────────────────────────────────────────────────────────────

    /**
     * Los factores de domingo que no cuadran con la base dominical vigente.
     *
     * No corrige: avisa. El nocturno dominical debería ser la base más 0,35, la extra
     * dominical diurna la base más 1,25 y la nocturna la base más 1,75. Si alguien sube
     * la base del 80% al 90% y olvida los tres derivados, esto lo dice en pantalla en vez
     * de dejar que la planta entera se liquide mal durante un mes.
     *
     * @return array<int, array{parameter: PayrollParameter, current: float, expected: float}>
     */
    public function inconsistentSundayFactors(CarbonInterface $date, string $tenantId): array
    {
        $values = $this->allOn($date, $tenantId);
        $base = $values[PayrollParameter::SurchargeSunday->value] ?? null;

        if ($base === null) {
            return [];
        }

        $problems = [];

        foreach (PayrollParameter::cases() as $parameter) {
            $rule = $parameter->derivedFromSunday();

            if ($rule === null || ! array_key_exists($parameter->value, $values)) {
                continue;
            }

            $expected = round($base + $rule['extra'], 4);
            $current = round($values[$parameter->value], 4);

            if (abs($expected - $current) > 0.0001) {
                $problems[] = ['parameter' => $parameter, 'current' => $current, 'expected' => $expected];
            }
        }

        return $problems;
    }

    private function guardRange(PayrollParameter $parameter, float $value): void
    {
        if ($value < 0 || $value > $parameter->maxValue()) {
            throw PayrollParameterException::outOfRange($parameter, $value);
        }
    }
}
