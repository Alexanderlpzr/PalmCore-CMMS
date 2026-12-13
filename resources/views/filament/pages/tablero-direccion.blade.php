@php
    $d = $this->data();
    $c = $d['current'];
    $y = $d['ytd'];
    $g = $d['management'];
    $s = $g['summary'];
    $planta = $g['plant'];
    $meses = \App\Domain\Commercial\Services\MonthlyManagementReport::MONTHS;
    $cortos = \App\Filament\Pages\PlanAnual::MONTHS;
    $mes = $meses[$this->month];
    $tn = fn (?float $v, int $dec = 0): string => $v === null ? '—' : number_format($v, $dec, ',', '.');
    $pesos = fn (?float $v): string => $v === null ? '—' : '$ '.number_format($v, 0, ',', '.');
    $millones = fn (?float $v): string => $v === null ? '—' : '$ '.number_format($v / 1_000_000, 0, ',', '.').' M';
    $pct = fn (?float $v): string => $v === null ? '—' : number_format($v, 1, ',', '.').' %';
    $avance = fn (?float $ratio): ?float => $ratio === null ? null : $ratio * 100;
    // Verde desde el 95 % del plan, ámbar desde el 85 %, rojo por debajo.
    $tono = fn (?float $ratio): string => match (true) {
        $ratio === null => 'neutral',
        $ratio >= 0.95 => 'ok',
        $ratio >= 0.85 => 'warning',
        default => 'danger',
    };
    $celda = 'text-right tabular-nums px-2 py-1.5 border-b border-gray-100 dark:border-white/5 whitespace-nowrap';
    $celdaTh = 'text-right font-semibold px-2 py-2 border-b border-gray-200 dark:border-white/10 whitespace-nowrap';
    $mt = $d['maintenance_month'];
    $presupuestoMes = $mt['budget'] ?? null;
    $futuro = fn (int $n): bool => $d['months'][$n]['future'];
    $cartera = $g['aging_buckets'];
    $carteraTotal = array_sum($cartera);
    $tramos = [
        'current' => ['Al día', '#1a7e42'],
        'd30' => ['1 a 30 días', '#e3b341'],
        'd60' => ['31 a 60', '#e08a2c'],
        'd90' => ['61 a 90', '#d4572a'],
        'over90' => ['Más de 90', '#a3262a'],
    ];
    $nacional = $d['mix']['year']['real_share'];
@endphp

<x-filament-panels::page>
    <div class="flex flex-wrap items-center gap-3">
        <x-filament::input.wrapper class="w-28">
            <x-filament::input type="number" wire:model.live.debounce.500ms="year" min="2020" max="2100" aria-label="Año" />
        </x-filament::input.wrapper>
        <x-filament::input.wrapper class="w-44">
            <x-filament::input.select wire:model.live="month" aria-label="Mes">
                @foreach ($meses as $numero => $nombre)
                    <option value="{{ $numero }}">{{ $nombre }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
        <span class="text-sm text-gray-500 dark:text-gray-400">
            {{ $mes }} de {{ $this->year }} y lo que va del año hasta {{ mb_strtolower($mes) }}, {{ match (true) { ! $g['has_plan'] => 'sin plan para el año', str_starts_with($g['plan_label'], 'reproyección') => 'contra la '.$g['plan_label'], default => 'contra el '.$g['plan_label'] } }}.
        </span>
    </div>

    {{-- Las cifras del mes. --}}
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <x-fronda.hero
            class="lg:col-span-2"
            :label="'Ventas facturadas · '.$mes"
            :value="$c['invoiced'] / 1_000_000"
            prefix="$ "
            suffix=" M"
            :badge="'Año: '.$millones($y['invoiced'])"
            icon="heroicon-o-banknotes"
        >
            <div class="grid gap-3 sm:grid-cols-2">
                @if ($g['has_plan'] && $s['oil_month_projected'] > 0)
                    <x-fronda.progress light :percent="$avance($s['oil_month_ratio'])"
                        :label="'Aceite del mes: '.$tn($s['oil_month_dispatched']).' de '.$tn($s['oil_month_projected']).' tn'" />
                @endif
                @if ($g['has_plan'] && $s['oil_ytd_projected'] > 0)
                    <x-fronda.progress light :percent="$avance($s['oil_ytd_ratio'])"
                        :label="'Aceite del año: '.$tn($s['oil_ytd_dispatched']).' de '.$tn($s['oil_ytd_projected']).' tn'" />
                @endif
            </div>
            <x-slot name="stats">
                <x-fronda.hero-stat label="Precio del aceite" :value="$pesos($s['oil_price_month'])" detail="Por tonelada facturada en el mes" />
                <x-fronda.hero-stat label="Por cobrar" :value="$millones($d['receivable'])" :detail="$d['overdue'] > 0 ? 'Vencido '.$millones($d['overdue']) : 'Nada vencido'" />
            </x-slot>
        </x-fronda.hero>

        <div class="grid grid-cols-1 gap-4">
            <x-fronda.kpi label="Costo de transformación por tonelada" :value="$pesos($c['cost_per_ton'])" icon="heroicon-o-scale"
                :detail="$y['cost_per_ton'] === null ? 'Personal más mantenimiento, por tonelada procesada' : 'Año: $ '.number_format($y['cost_per_ton'], 0, ',', '.').' por tonelada'"
                role="button" tabindex="0" class="cursor-pointer transition hover:-translate-y-0.5 hover:shadow-md" x-on:click="$dispatch('fronda-ver', 'composicion')" />
            <x-fronda.kpi label="Fruta recibida" :value="$tn($s['fruit_month_received']).' tn'" icon="heroicon-o-truck"
                :percent="$g['has_plan'] && $s['fruit_month_projected'] > 0 ? min(100, $avance($s['fruit_month_ratio'])) : null"
                :tone="$tono($s['fruit_ytd_ratio'])"
                :detail="$g['has_plan'] && $s['fruit_month_projected'] > 0
                    ? 'De '.$tn($s['fruit_month_projected']).' proyectadas · año '.($s['fruit_ytd_ratio'] === null ? '—' : $tn($s['fruit_ytd_ratio'] * 100).' %')
                    : 'Año: '.$tn($s['fruit_ytd_received']).' tn'" />
        </div>
    </div>

    {{-- Comercial. --}}
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <x-filament::section>
            <x-slot name="heading">Aceite por cliente · en el año</x-slot>
            <x-slot name="description">Lo despachado hasta {{ mb_strtolower($mes) }} contra lo proyectado, por peso de llegada.</x-slot>
            @if ($g['customers'] === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">No hay plan ni despachos de aceite en el año.</p>
            @else
                <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-gray-500 dark:text-gray-400">
                            <th class="py-1.5 text-left font-medium">Cliente</th>
                            <th class="py-1.5 pl-3 text-right font-medium">Proyectado</th>
                            <th class="py-1.5 pl-3 text-right font-medium">Despachado</th>
                            <th class="w-32 py-1.5 pl-3 text-left font-medium">Cumplimiento</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($g['customers'] as $cliente)
                            @php $r = $cliente['ytd_ratio']; @endphp
                            <tr wire:key="cli-{{ $loop->index }}" class="border-t border-gray-100 dark:border-white/5">
                                <td class="py-1.5 pr-2">{{ $cliente['name'] }}</td>
                                <td class="py-1.5 text-right tabular-nums">{{ $tn($cliente['ytd_projected']) }}</td>
                                <td class="py-1.5 text-right tabular-nums">{{ $tn($cliente['ytd_dispatched']) }}</td>
                                <td class="py-1.5 pl-3">
                                    @if ($r === null)
                                        <span class="text-xs text-gray-500">Sin plan</span>
                                    @else
                                        <div class="flex items-center gap-2">
                                            <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                                                <div @class(['h-full rounded-full', 'bg-success-500' => $tono($r) === 'ok', 'bg-warning-500' => $tono($r) === 'warning', 'bg-danger-500' => $tono($r) === 'danger']) style="width: {{ min(100, $r * 100) }}%"></div>
                                            </div>
                                            <span class="w-10 text-right text-xs tabular-nums">{{ $tn($r * 100) }} %</span>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        <tr class="border-t border-gray-200 font-semibold dark:border-white/10">
                            <td class="py-1.5">Total aceite</td>
                            <td class="py-1.5 text-right tabular-nums">{{ $tn($s['oil_ytd_projected']) }}</td>
                            <td class="py-1.5 text-right tabular-nums">{{ $tn($s['oil_ytd_dispatched']) }}</td>
                            <td class="py-1.5 pl-3 text-xs tabular-nums">{{ $s['oil_ytd_ratio'] === null ? '' : $tn($s['oil_ytd_ratio'] * 100).' %' }}</td>
                        </tr>
                    </tbody>
                </table>
                </div>
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                    Palmiste en el año: {{ $tn($s['pko_ytd_dispatched']) }} tn.
                    Aceite nacional: <span @class(['font-semibold', 'text-danger-600' => \App\Domain\Commercial\Enums\Market::nationalShareTone($nacional) === 'danger', 'text-warning-700' => \App\Domain\Commercial\Enums\Market::nationalShareTone($nacional) === 'warning', 'text-success-600' => \App\Domain\Commercial\Enums\Market::nationalShareTone($nacional) === 'success'])>{{ $nacional === null ? '—' : $pct($nacional * 100) }}</span> de lo despachado.
                </p>
            @endif
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Cartera por antigüedad · hoy</x-slot>
            <x-slot name="description">{{ $millones($carteraTotal) }} por cobrar, según el plazo de pago de cada cliente.</x-slot>
            @if ($carteraTotal <= 0)
                <p class="text-sm text-gray-500 dark:text-gray-400">No hay facturas por cobrar.</p>
            @else
                <div class="flex h-3 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                    @foreach ($tramos as $clave => [$nombre, $color])
                        @if ($cartera[$clave] > 0)
                            <div style="width: {{ $cartera[$clave] / $carteraTotal * 100 }}%; background-color: {{ $color }}" title="{{ $nombre }}: {{ $millones($cartera[$clave]) }}"></div>
                        @endif
                    @endforeach
                </div>
                <div class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-xs sm:grid-cols-3">
                    @foreach ($tramos as $clave => [$nombre, $color])
                        <span class="flex items-center gap-1.5 text-gray-600 dark:text-gray-300">
                            <span class="h-2.5 w-2.5 shrink-0 rounded-full" style="background-color: {{ $color }}"></span>
                            {{ $nombre }}: <span class="font-semibold tabular-nums">{{ $millones($cartera[$clave]) }}</span>
                        </span>
                    @endforeach
                </div>
                <div class="mt-4 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-gray-500 dark:text-gray-400">
                            <th class="py-1.5 text-left font-medium">Quién debe más</th>
                            <th class="py-1.5 text-right font-medium">Debe</th>
                            <th class="py-1.5 text-right font-medium">Vencido</th>
                            <th class="py-1.5 text-right font-medium">Atraso</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($g['debtors'] as $deudor)
                            <tr wire:key="deu-{{ $loop->index }}" class="border-t border-gray-100 dark:border-white/5">
                                <td class="py-1.5 pr-2">{{ $deudor['name'] }}</td>
                                <td class="py-1.5 text-right tabular-nums">{{ $millones($deudor['total']) }}</td>
                                <td @class(['py-1.5 text-right tabular-nums', 'font-semibold text-danger-600' => $deudor['overdue'] > 0])>{{ $deudor['overdue'] > 0 ? $millones($deudor['overdue']) : '—' }}</td>
                                <td class="py-1.5 text-right tabular-nums">{{ $deudor['oldest_days'] > 0 ? $deudor['oldest_days'].' d' : 'Al día' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
            @endif
        </x-filament::section>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        @livewire(\App\Filament\Widgets\Executive\PlanVsRealChart::class, [
            'chartHeading' => 'Aceite despachado contra el plan',
            'chartDescription' => 'Toneladas por mes de cargue, por peso de llegada.',
            'labels' => array_values($cortos),
            'real' => array_values(array_map(fn ($n) => $futuro($n) ? null : round($g['oil_dispatched_months'][$n], 1), array_combine(range(1, 12), range(1, 12)))),
            'plan' => array_values(array_map(fn ($v) => round($v, 1), $g['oil_projected_months'])),
            'realLabel' => 'Despachado',
        ], key('dir-aceite-'.$this->year))

        @livewire(\App\Filament\Widgets\Executive\PlanVsRealChart::class, [
            'chartHeading' => 'Fruta recibida contra la proyectada',
            'chartDescription' => 'Toneladas por mes, de todos los proveedores.',
            'labels' => array_values($cortos),
            'real' => array_values(array_map(fn ($n) => $futuro($n) ? null : round($g['fruit_real_months'][$n], 1), array_combine(range(1, 12), range(1, 12)))),
            'plan' => array_values(array_map(fn ($v) => round($v, 1), $g['fruit_plan_months'])),
            'realLabel' => 'Recibida',
        ], key('dir-fruta-'.$this->year))
    </div>

    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
        <x-filament::section>
            <x-slot name="heading">Quién más compra · en el año</x-slot>
            @if ($g['top_invoiced'] === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">Sin facturas en el año.</p>
            @else
                <ol class="space-y-1.5 text-sm">
                    @foreach ($g['top_invoiced'] as $cliente => $valor)
                        <li class="flex justify-between gap-2">
                            <span class="truncate">{{ $loop->iteration }}. {{ $cliente }}</span>
                            <span class="tabular-nums font-semibold">{{ $millones($valor) }}</span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Ofertas abiertas</x-slot>
            <p class="text-2xl font-bold tabular-nums">{{ $g['offers_open'] }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $tn($g['offers_open_tons']) }} tn por despachar en ofertas firmadas.</p>
            @if ($g['offers_ending'] !== [])
                <p class="mt-2 text-sm text-warning-700 dark:text-warning-400">{{ count($g['offers_ending']) }} con un último cargue o menos.</p>
            @endif
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Planta · {{ $mes }}</x-slot>
            <dl class="space-y-1.5 text-sm">
                <div class="flex justify-between gap-2"><dt>Fruta procesada</dt><dd class="tabular-nums font-semibold">{{ $tn($c['tons']) }} tn</dd></div>
                <div class="flex justify-between gap-2"><dt>Aceite esperado del plan</dt><dd class="tabular-nums">{{ $planta['expected_cpo'] > 0 ? $tn($planta['expected_cpo']).' tn' : '—' }}</dd></div>
                <div class="flex justify-between gap-2"><dt>TEA del plan</dt><dd class="tabular-nums">{{ $planta['tea'] ? $pct($planta['tea']) : '—' }}</dd></div>
                <div class="flex justify-between gap-2"><dt>Aceite producido (tanques)</dt><dd class="tabular-nums">{{ $planta['produced'] > 0 ? $tn($planta['produced']).' tn' : 'Sin medición' }}</dd></div>
                <div class="flex justify-between gap-2"><dt>Palmiste en inventario</dt><dd class="tabular-nums">{{ $planta['inventory'] ? $tn($planta['inventory']['pko'], 1).' tn' : '—' }}</dd></div>
            </dl>
        </x-filament::section>
    </div>

    {{-- Planta, costos y personas. --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <x-fronda.kpi label="Costo de personal" :value="$millones($c['personnel'])" icon="heroicon-o-user-group"
            :detail="'Año: '.$millones($y['personnel']).($d['personnel_estimated'] ? ' · estimado: hay horas sin confirmar' : '')"
            role="button" tabindex="0" class="cursor-pointer transition hover:-translate-y-0.5 hover:shadow-md" x-on:click="$dispatch('fronda-ver', 'composicion')" />
        <x-fronda.kpi label="Costo de mantenimiento" :value="$millones($c['maintenance'])" icon="heroicon-o-wrench-screwdriver"
            :tone="$presupuestoMes !== null && ($c['maintenance'] ?? 0) > $presupuestoMes ? 'danger' : 'neutral'"
            :percent="$presupuestoMes ? min(100, ($c['maintenance'] ?? 0) / $presupuestoMes * 100) : null" color="#00384C"
            :detail="$presupuestoMes !== null ? 'De '.$millones($presupuestoMes).' presupuestados · '.($mt['work_orders'] ?? 0).' OT' : ($mt['work_orders'] ?? 0).' OT cerradas · sin presupuesto'"
            role="button" tabindex="0" class="cursor-pointer transition hover:-translate-y-0.5 hover:shadow-md" x-on:click="$dispatch('fronda-ver', 'composicion')" />
        <x-fronda.kpi label="Disponibilidad de planta" :value="$pct($c['availability'])" icon="heroicon-o-cog-6-tooth"
            :detail="'Eficiencia '.$pct($c['efficiency'])" />
        <x-fronda.kpi label="Energía por tonelada" :value="$c['kwh_per_ton'] === null ? '—' : $tn($c['kwh_per_ton'], 1).' kWh'" icon="heroicon-o-bolt"
            :detail="'Año: '.($y['kwh_per_ton'] === null ? '—' : $tn($y['kwh_per_ton'], 1).' kWh/tn')"
            role="button" tabindex="0" class="cursor-pointer transition hover:-translate-y-0.5 hover:shadow-md" x-on:click="$dispatch('fronda-ver', 'mes')" />
        <x-fronda.kpi label="Aceite en tanques"
            :value="! $d['tanks'] ? 'Sin medir' : ($d['tanks']['stale'] ? 'Hay que medir' : $tn($d['tanks']['total'], 1).' tn')"
            icon="heroicon-o-beaker"
            :tone="$d['tanks'] && $d['tanks']['stale'] ? 'warning' : 'neutral'"
            :detail="$d['tanks'] ? 'Medición del '.$d['tanks']['date']->format('d/m/Y') : null" />
        <x-fronda.kpi label="Costo en el año" :value="$millones($y['cost'])" icon="heroicon-o-calculator"
            :detail="'Mantenimiento '.$millones($y['maintenance']).($y['maintenance_budget'] > 0 ? ' de '.$millones($y['maintenance_budget']) : '')"
            role="button" tabindex="0" class="cursor-pointer transition hover:-translate-y-0.5 hover:shadow-md" x-on:click="$dispatch('fronda-ver', 'mes')" />
        <x-fronda.kpi label="Trabajadores activos" :value="(string) $d['headcount']" icon="heroicon-o-identification"
            :detail="count($d['personnel_areas']).' áreas con costo en el mes'" />
        <x-fronda.kpi label="Hallazgos SST abiertos" :value="(string) $d['sst_open']" icon="heroicon-o-shield-exclamation"
            :tone="$d['sst_overdue'] > 0 ? 'danger' : 'ok'"
            :detail="$d['sst_overdue'] > 0 ? $d['sst_overdue'].' vencidos' : 'Ninguno vencido'" />
    </div>

    {{-- El detalle, en pestañas (2026-11-19); las tarjetas de costos abren la suya. --}}
    <x-fronda.pestanas :pestanas="['mes' => 'Mes a mes', 'composicion' => 'De qué se compone']">
    <x-fronda.pestana nombre="mes">
    <x-filament::section>
        <x-slot name="heading">Mes a mes</x-slot>
        <x-slot name="description">Cada fila es el total de un área; el mes elegido va resaltado. Lo de los meses que no han llegado queda en blanco.</x-slot>
        <div class="overflow-x-auto -mx-2 px-2">
            <table class="w-full text-sm border-separate border-spacing-0">
                <thead>
                    <tr class="text-gray-600 dark:text-gray-300">
                        <th class="sticky left-0 z-10 bg-white dark:bg-gray-900 text-left font-semibold px-2 py-2 border-b border-gray-200 dark:border-white/10">Indicador</th>
                        @foreach ($cortos as $n => $corto)
                            <th @class([$celdaTh, 'bg-primary-50 dark:bg-primary-500/10' => $n === (int) $this->month])>{{ $corto }}</th>
                        @endforeach
                        <th class="{{ $celdaTh }} border-l">Año</th>
                    </tr>
                </thead>
                <tbody>
                    @php
                        $hasta = fn (array $meses): float => array_sum(array_intersect_key($meses, array_flip(range(1, (int) $this->month))));
                        $filas = [
                            ['Aceite proyectado (tn)', fn ($n) => $g['oil_projected_months'][$n], fn ($v) => $tn($v), $tn($hasta($g['oil_projected_months'])), false],
                            ['Aceite despachado (tn)', fn ($n) => $d['months'][$n]['oil'], fn ($v) => $tn($v), $tn($y['oil']), true],
                            ['Fruta proyectada (tn)', fn ($n) => $g['fruit_plan_months'][$n], fn ($v) => $tn($v), $tn($hasta($g['fruit_plan_months'])), false],
                            ['Fruta recibida (tn)', fn ($n) => $g['fruit_real_months'][$n], fn ($v) => $tn($v), $tn($hasta($g['fruit_real_months'])), true],
                            ['Fruta procesada (tn)', fn ($n) => $d['months'][$n]['tons'], fn ($v) => $tn($v), $tn($y['tons']), true],
                            ['Facturado', fn ($n) => $d['months'][$n]['invoiced'], fn ($v) => $millones($v), $millones($y['invoiced']), true],
                            ['Costo de personal', fn ($n) => $d['months'][$n]['personnel'], fn ($v) => $millones($v), $millones($y['personnel']), true],
                            ['Costo de mantenimiento', fn ($n) => $d['months'][$n]['maintenance'], fn ($v) => $millones($v), $millones($y['maintenance']), true],
                            ['Costo por tonelada', fn ($n) => $d['months'][$n]['cost_per_ton'], fn ($v) => $pesos($v), $pesos($y['cost_per_ton']), true],
                            ['kWh por tonelada', fn ($n) => $d['months'][$n]['kwh_per_ton'], fn ($v) => $tn($v, 1), $tn($y['kwh_per_ton'], 1), true],
                            ['Disponibilidad', fn ($n) => $d['months'][$n]['availability'], fn ($v) => $pct($v), '', true],
                        ];
                    @endphp
                    @foreach ($filas as [$nombre, $valorDe, $formato, $anual, $real])
                        <tr wire:key="dir-fila-{{ $loop->index }}" @class(['font-semibold' => $nombre === 'Costo por tonelada', 'text-gray-500 dark:text-gray-400' => ! $real])>
                            <td class="sticky left-0 z-10 bg-white dark:bg-gray-900 px-2 py-1.5 border-b border-gray-100 dark:border-white/5 whitespace-nowrap">{{ $nombre }}</td>
                            @foreach ($cortos as $n => $corto)
                                @php $valor = $valorDe($n); @endphp
                                <td @class([$celda, 'bg-primary-50 dark:bg-primary-500/10' => $n === (int) $this->month])>
                                    {{ $valor === null || ($real && $futuro($n)) || (is_numeric($valor) && (float) $valor == 0.0 && $futuro($n)) ? '' : $formato((float) $valor) }}
                                </td>
                            @endforeach
                            <td class="{{ $celda }} border-l font-semibold">{{ $anual }}</td>
                        </tr>
                    @endforeach
                    {{-- El semáforo de la Directora: lo nacional debe ser más de la mitad del aceite. --}}
                    @php
                        $semaforo = fn (?float $s): string => match (\App\Domain\Commercial\Enums\Market::nationalShareTone($s)) {
                            'danger' => 'bg-danger-100 text-danger-700 dark:bg-danger-500/20 dark:text-danger-300',
                            'warning' => 'bg-warning-100 text-warning-700 dark:bg-warning-500/20 dark:text-warning-300',
                            'success' => 'bg-success-100 text-success-700 dark:bg-success-500/20 dark:text-success-300',
                            default => '',
                        };
                    @endphp
                    <tr wire:key="dir-nacional" class="font-semibold">
                        <td class="sticky left-0 z-10 bg-white dark:bg-gray-900 px-2 py-1.5 border-b border-gray-100 dark:border-white/5 whitespace-nowrap">% aceite nacional</td>
                        @foreach ($cortos as $n => $corto)
                            @php $parte = $d['mix']['months'][$n]['real_share']; @endphp
                            <td @class([$celda, $semaforo($parte)])>{{ $parte === null ? '' : $pct($parte * 100) }}</td>
                        @endforeach
                        <td @class([$celda, 'border-l', $semaforo($d['mix']['year']['real_share'])])>{{ $d['mix']['year']['real_share'] === null ? '—' : $pct($d['mix']['year']['real_share'] * 100) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            Personal: jornales, novedades pagadas, recargos, horas extras y alimentación, sin prestaciones ni aportes (el mismo cálculo de «Costo de personal»). Mantenimiento: el costo real de las OT cerradas en el mes. Fruta procesada y energía: los indicadores mensuales de planta. Plan: {{ $g['plan_label'] }}. El costo por tonelada no es un margen: la compra de fruta no está en la plataforma.
        </p>
    </x-filament::section>
    </x-fronda.pestana>

    <x-fronda.pestana nombre="composicion">
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        @livewire(\App\Filament\Widgets\HumanResources\LaborCostPieChart::class, [
            'chartHeading' => 'Personal por área · '.$mes,
            'chartDescription' => 'Lo que costó cada área, en pesos. Totales: ningún sueldo individual.',
            'slices' => collect($d['personnel_areas'])->map(fn ($a) => ['label' => $a['label'].' ('.$a['people'].')', 'value' => $a['total'], 'color' => $a['color']])->all(),
        ], key('dir-areas-'.$this->year.'-'.$this->month))

        <x-filament::section>
            <x-slot name="heading">De qué se compone · {{ $mes }}</x-slot>
            <table class="w-full text-sm">
                <tbody>
                    @foreach ($d['personnel_concepts'] as $concepto)
                        <tr>
                            <td class="py-1.5"><span class="mr-2 inline-block h-2.5 w-2.5 rounded-full" style="background-color: {{ $concepto['color'] }}"></span>{{ $concepto['label'] }}</td>
                            <td class="py-1.5 text-right tabular-nums">{{ $pesos($concepto['total']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="border-t border-gray-200 font-semibold dark:border-white/10">
                        <td class="py-1.5">Personal</td>
                        <td class="py-1.5 text-right tabular-nums">{{ $pesos($c['personnel']) }}</td>
                    </tr>
                    @if ($mt)
                        @foreach (['labor' => 'Mano de obra de las OT', 'parts' => 'Repuestos', 'consumables' => 'Insumos', 'external' => 'Servicios externos'] as $clave => $nombre)
                            <tr>
                                <td class="py-1.5 pl-4 text-gray-600 dark:text-gray-300">{{ $nombre }}</td>
                                <td class="py-1.5 text-right tabular-nums">{{ $pesos($mt[$clave]) }}</td>
                            </tr>
                        @endforeach
                        <tr class="border-t border-gray-200 font-semibold dark:border-white/10">
                            <td class="py-1.5">Mantenimiento ({{ $mt['work_orders'] }} OT)</td>
                            <td class="py-1.5 text-right tabular-nums">{{ $pesos($mt['total']) }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </x-filament::section>
    </div>
    </x-fronda.pestana>
    </x-fronda.pestanas>

    {{-- Al final, debajo de toda la información (pedido del gerente, 2026-12-11): lo que está mal. --}}
    <x-filament::section>
        <x-slot name="heading">Requiere atención</x-slot>
        <x-slot name="description">La cartera, las ofertas y los tanques son de hoy; el plan, del año hasta {{ mb_strtolower($mes) }}.</x-slot>

        @if ($d['attention'] === [])
            <div class="flex items-center gap-3 rounded-xl bg-success-50 px-4 py-3 text-sm text-success-800 dark:bg-success-500/10 dark:text-success-300">
                <x-filament::icon icon="heroicon-o-check-circle" class="h-5 w-5 shrink-0" />
                Nada fuera de lo normal: cartera al día, ventas y fruta en el plan.
            </div>
        @else
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                @foreach ($d['attention'] as $aviso)
                    @php $url = $this->attentionUrl($aviso['link']); @endphp
                    <{{ $url ? 'a' : 'div' }} @if ($url) href="{{ $url }}" @endif
                        wire:key="aviso-{{ $aviso['link'] }}"
                        @class([
                            'group flex gap-3 rounded-xl border-l-4 bg-gray-50 px-4 py-3 dark:bg-white/5',
                            'transition hover:bg-gray-100 dark:hover:bg-white/10' => $url,
                            'border-danger-500' => $aviso['tone'] === 'danger',
                            'border-warning-500' => $aviso['tone'] === 'warning',
                        ])>
                        <x-filament::icon
                            :icon="$aviso['tone'] === 'danger' ? 'heroicon-o-exclamation-circle' : 'heroicon-o-exclamation-triangle'"
                            @class(['mt-0.5 h-5 w-5 shrink-0', 'text-danger-600' => $aviso['tone'] === 'danger', 'text-warning-700' => $aviso['tone'] === 'warning'])
                        />
                        <div class="min-w-0">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $aviso['title'] }}</p>
                            <p class="text-sm text-gray-600 dark:text-gray-300">{{ $aviso['detail'] }}@if ($url) <span class="text-primary-600 dark:text-primary-400 group-hover:underline">Ver →</span>@endif</p>
                        </div>
                    </{{ $url ? 'a' : 'div' }}>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
