<?php

namespace App\Domain\Commercial\Support;

use App\Models\SalesDispatch;
use Illuminate\Support\Collection;

/**
 * Un camión cuya llegada se partió en varias facturas: la oferta se acabó a mitad del
 * cargue y el resto pasó a la siguiente. El Excel lo anota en una fila por factura, y cada
 * fila repite el peso de salida del camión entero; sumadas, contaban la salida dos o tres
 * veces (merma falsa, precio por tonelada bajo, producción de los tanques inflada).
 *
 * Se reconoce porque las filas comparten día, placa, cliente, remisión y peso de salida, y
 * lo que llegó en todas suma ese peso. La salida se reparte entonces según lo que llegó en
 * cada parte, y la última se queda con lo que falte para que la suma dé el camión exacto.
 */
final class SplitLoad
{
    /** Cuánto puede diferir lo que llegó, sumado, del peso con que salió el camión. */
    public const TOLERANCE_TONS = 0.5;

    /**
     * La salida de cada parte, o null si las filas no son un camión partido (dos viajes
     * del mismo camión el mismo día llegan con el doble de lo que salió en cada uno).
     *
     * @param  list<float|null>  $arrivals  lo que llegó en cada parte, en orden
     * @return list<float>|null
     */
    public static function share(float $departure, array $arrivals): ?array
    {
        if (count($arrivals) < 2 || in_array(null, $arrivals, true)) {
            return null;
        }

        $total = array_sum($arrivals);

        if ($total <= 0 || abs($total - $departure) > self::TOLERANCE_TONS) {
            return null;
        }

        $parts = [];
        $assigned = 0.0;
        $last = array_key_last($arrivals);

        foreach ($arrivals as $index => $arrival) {
            $part = $index === $last
                ? round($departure - $assigned, 2)
                : round($departure * $arrival / $total, 2);
            $assigned += $part;
            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * Reparte la salida de los camiones partidos que ya están en Fronda. Lo que el Excel
     * diga la próxima vez llega ya repartido, así que también se anota como lo que dijo.
     *
     * @return int cuántos cargues cambiaron
     */
    public static function rebalanceStored(): int
    {
        $changed = 0;

        SalesDispatch::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereNotNull('plate')
            // UUIDv7: en el orden en que se crearon, que es el de las filas del Excel.
            ->orderBy('id')
            ->get()
            ->groupBy(fn (SalesDispatch $dispatch): string => implode('|', [
                $dispatch->tenant_id,
                $dispatch->product->value,
                $dispatch->loaded_on->toDateString(),
                $dispatch->plate,
                $dispatch->customer_id,
                (string) $dispatch->remission_number,
                number_format((float) $dispatch->departure_weight_tons, 2, '.', ''),
            ]))
            ->each(function (Collection $parts) use (&$changed): void {
                $shares = self::share(
                    (float) $parts->first()->departure_weight_tons,
                    $parts->map(fn (SalesDispatch $part): ?float => $part->arrival_weight_tons === null ? null : (float) $part->arrival_weight_tons)->values()->all(),
                );

                if ($shares === null) {
                    return;
                }

                $parts->values()->each(function (SalesDispatch $part, int $index) use ($shares, &$changed): void {
                    $share = number_format($shares[$index], 2, '.', '');
                    $snapshot = $part->import_snapshot;

                    if ($snapshot !== null) {
                        $snapshot['departure_weight_tons'] = $share;
                    }

                    $part->fill(['departure_weight_tons' => $share, 'import_snapshot' => $snapshot])->save();
                    $changed++;
                });
            });

        return $changed;
    }
}
