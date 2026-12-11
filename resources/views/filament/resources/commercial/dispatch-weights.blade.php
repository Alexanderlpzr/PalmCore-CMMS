{{-- Salida contra llegada de un viaje (2026-12-11): el peso y la acidez, lado a lado, con la diferencia. --}}
@php
    /** @var \App\Models\SalesDispatch $despacho */
    $despacho = $getRecord();
    $limite = \App\Domain\Commercial\Support\CommercialSettings::for($despacho->tenant_id)->acidityLimit;
    $cifra = fn (?float $valor, int $decimales = 2): string => number_format((float) $valor, $decimales, ',', '.');
    $conSigno = fn (float $valor, int $decimales = 2): string => ($valor > 0 ? '+' : ($valor < 0 ? '−' : '')).number_format(abs($valor), $decimales, ',', '.');

    $salida = (float) $despacho->departure_weight_tons;
    $llegada = $despacho->arrival_weight_tons === null ? null : (float) $despacho->arrival_weight_tons;
    $cambioPeso = $llegada === null ? null : round($llegada - $salida, 2);
    $cambioPesoPct = $cambioPeso === null || $salida <= 0 ? null : $cambioPeso / $salida * 100;

    $acidezSalida = $despacho->departure_acidity === null ? null : (float) $despacho->departure_acidity;
    $acidezLlegada = $despacho->arrival_acidity === null ? null : (float) $despacho->arrival_acidity;
    $cambioAcidez = $acidezSalida === null || $acidezLlegada === null ? null : round($acidezLlegada - $acidezSalida, 2);

    $th = 'px-3 py-1.5 text-right font-medium text-gray-500 dark:text-gray-400 whitespace-nowrap';
    $td = 'px-3 py-2 text-right tabular-nums whitespace-nowrap';
    $tono = fn (?float $cambio): string => match (true) {
        $cambio === null || $cambio == 0 => 'text-gray-500 dark:text-gray-400',
        $cambio < 0 => 'text-danger-600 dark:text-danger-400',
        default => 'text-success-600 dark:text-success-400',
    };
@endphp

<div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
    <table class="w-full text-sm">
        <thead class="bg-gray-50 dark:bg-white/5">
            <tr>
                <th class="px-3 py-1.5 text-left font-medium text-gray-500 dark:text-gray-400"></th>
                <th class="{{ $th }}">Salida</th>
                <th class="{{ $th }}">Llegada</th>
                <th class="{{ $th }}">Diferencia</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
            <tr>
                <td class="px-3 py-2 font-semibold text-gray-950 dark:text-white">Peso</td>
                <td class="{{ $td }} text-base font-semibold text-gray-950 dark:text-white">{{ $cifra($salida) }} tn</td>
                <td class="{{ $td }} text-base font-semibold text-gray-950 dark:text-white">
                    {{ $llegada === null ? 'En tránsito' : $cifra($llegada).' tn' }}
                </td>
                <td class="{{ $td }} text-base font-bold {{ $tono($cambioPeso) }}">
                    @if ($cambioPeso === null)
                        —
                    @elseif ($cambioPeso == 0)
                        Sin diferencia
                    @else
                        {{ $conSigno($cambioPeso) }} tn
                        <span class="block text-xs font-medium">{{ $conSigno($cambioPesoPct) }} % · {{ $conSigno($cambioPeso * 1000, 0) }} kg</span>
                    @endif
                </td>
            </tr>
            <tr>
                <td class="px-3 py-2 font-semibold text-gray-950 dark:text-white">Acidez</td>
                <td @class([$td, 'text-base font-semibold', 'text-danger-600 dark:text-danger-400' => $acidezSalida > $limite, 'text-gray-950 dark:text-white' => $acidezSalida <= $limite])>
                    {{ $acidezSalida === null ? '—' : $cifra($acidezSalida).' %' }}
                </td>
                <td @class([$td, 'text-base font-semibold', 'text-danger-600 dark:text-danger-400' => $acidezLlegada > $limite, 'text-gray-950 dark:text-white' => $acidezLlegada <= $limite])>
                    {{ $acidezLlegada === null ? ($llegada === null ? 'En tránsito' : '—') : $cifra($acidezLlegada).' %' }}
                </td>
                {{-- Que la acidez suba es lo malo: el tono va al revés del peso. --}}
                <td class="{{ $td }} text-base font-bold {{ $tono($cambioAcidez === null ? null : -$cambioAcidez) }}">
                    @if ($cambioAcidez === null)
                        —
                    @elseif ($cambioAcidez == 0)
                        Sin diferencia
                    @else
                        {{ $conSigno($cambioAcidez) }} puntos
                    @endif
                </td>
            </tr>
        </tbody>
    </table>
    <p class="px-3 py-1.5 text-xs text-gray-500 dark:text-gray-400 border-t border-gray-100 dark:border-white/5">
        Diferencia = llegada menos salida. En rojo, el peso que se perdió en el viaje y la acidez por encima del {{ $cifra($limite, 1) }} %.
    </p>
</div>
