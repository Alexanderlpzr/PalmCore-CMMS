@php
    use App\Filament\Platform\Widgets\ServerHistoryChart;
    use App\Support\ServerUnits;

    $card = 'rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-900';
    $title = 'text-base font-semibold text-gray-900 dark:text-white';
    $hint = 'mt-0.5 text-sm text-gray-500 dark:text-gray-400';
@endphp

<x-filament-panels::page>

    @if ($sample === null)
        <x-fronda.empty-state icon="heroicon-o-server-stack" heading="Todavía no hay mediciones">
            El servidor se mide solo cada quince minutos. Para no esperar, use «Medir ahora».
        </x-fronda.empty-state>
    @else
        {{-- Cómo está ahora --}}
        <section class="grid grid-cols-1 gap-4 lg:grid-cols-2" aria-label="Cómo está ahora">
            <x-fronda.hero
                label="Disco usado"
                :value="$diskPercent"
                :missing="$diskPercent === null"
                suffix=" %"
                icon="heroicon-o-server-stack"
                :badge="$diskPercent >= $criticalPercent ? 'Casi lleno' : ($diskPercent >= $warningPercent ? 'Se está llenando' : 'Con espacio')"
            >
                <x-fronda.progress :percent="$diskPercent" light />
                <p class="mt-3 text-sm text-white/90">{{ $forecast }}</p>
                <x-slot:stats>
                    <x-fronda.hero-stat label="En uso" :value="ServerUnits::bytes($sample->disk_used)" :detail="'de '.ServerUnits::bytes($sample->disk_total)" />
                    <x-fronda.hero-stat label="Libre" :value="ServerUnits::bytes($sample->disk_total - $sample->disk_used)" detail="para crecer" />
                </x-slot:stats>
            </x-fronda.hero>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <x-fronda.kpi
                    label="Memoria en uso"
                    :value="$memoryPercent === null ? '—' : round($memoryPercent).' %'"
                    :detail="$memoryPercent === null ? 'No se pudo leer en este equipo.' : ServerUnits::bytes($sample->memory_used).' de '.ServerUnits::bytes($sample->memory_total)"
                    :tone="$memoryPercent >= 90 ? 'warning' : 'neutral'"
                    icon="heroicon-o-square-3-stack-3d"
                />
                <x-fronda.kpi
                    :label="'Procesador, '.mb_strtolower($current->label())"
                    :value="$cpu['busy_percent'] === null ? '—' : round($cpu['busy_percent']).' %'"
                    :detail="$cpu['busy_percent'] === null ? 'Hacen falta dos mediciones para saberlo.' : 'ocupado en promedio'"
                    :tone="$cpu['busy_percent'] >= 80 ? 'warning' : 'neutral'"
                    icon="heroicon-o-cpu-chip"
                />
                <x-fronda.kpi
                    label="Archivos de los usuarios"
                    :value="ServerUnits::bytes($userFiles)"
                    detail="fotos, documentos y adjuntos"
                    icon="heroicon-o-photo"
                />
                <x-fronda.kpi
                    label="Base de datos"
                    :value="ServerUnits::bytes($database)"
                    detail="todo lo que se registra"
                    icon="heroicon-o-circle-stack"
                />
            </div>
        </section>

        @unless ($hostReported)
            <p class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                Falta el informe del programa que mide desde el servidor. Mientras llega, la caché de los
                despliegues y la aplicación quedan sumadas en «Sistema operativo y otros», y no se puede
                separar lo que trabaja cada servicio.
            </p>
        @endunless

        {{-- En qué se va el disco y la memoria: es de ahora, no depende del período --}}
        <section class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
            <div class="{{ $card }}">
                <h2 class="{{ $title }}">En qué se va el disco</h2>
                <p class="{{ $hint }}">Ahora, sobre {{ ServerUnits::bytes($sample->disk_used) }} en uso.</p>
                <x-fronda.reparto :rows="$diskRows" class="mt-5" />
            </div>

            <div class="space-y-4">
                <div class="{{ $card }}">
                    <h2 class="{{ $title }}">Quién ocupa la memoria</h2>
                    <p class="{{ $hint }}">Ahora, sobre {{ ServerUnits::bytes($sample->memory_total) }} que tiene.</p>
                    <x-fronda.reparto :rows="$memoryRows" class="mt-5" empty="No se pudo leer la memoria en este equipo." />
                </div>
                <div class="{{ $card }}">
                    <h2 class="{{ $title }}">Qué archivos suben las personas</h2>
                    <p class="{{ $hint }}">Ahora, sobre {{ ServerUnits::bytes(array_sum(array_column($companies, 'bytes'))) }}.</p>
                    <x-fronda.reparto :rows="$fileRows" class="mt-5" empty="Nadie ha subido archivos todavía." />
                </div>
            </div>
        </section>

        {{-- De aquí para abajo, el período --}}
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-6 dark:border-gray-700">
            <div>
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">El uso en el tiempo</h2>
                <p class="{{ $hint }}">Desde el {{ $current->start()->locale('es')->translatedFormat('j \d\e F') }}.</p>
            </div>
            <x-filament::tabs label="Período">
                @foreach ($periods as $option)
                    <x-filament::tabs.item
                        :active="$option === $current"
                        wire:click="$set('period', '{{ $option->value }}')"
                    >
                        {{ $option->label() }}
                    </x-filament::tabs.item>
                @endforeach
            </x-filament::tabs>
        </div>

        @livewire(ServerHistoryChart::class, ['period' => $period], key('server-history'))

        <section class="grid grid-cols-1 items-start gap-4 xl:grid-cols-2">
            <div class="{{ $card }}">
                <h2 class="{{ $title }}">En qué trabaja el procesador</h2>
                <p class="{{ $hint }}">
                    @if ($cpu['busy_percent'] === null)
                        Hacen falta dos mediciones para saberlo.
                    @else
                        Trabajó {{ ServerUnits::seconds($cpu['seconds']) }}; el {{ 100 - (int) round($cpu['busy_percent']) }} % del tiempo estuvo libre.
                    @endif
                </p>
                <x-fronda.reparto :rows="$cpuRows" class="mt-5" />
                <p class="mt-5 border-t border-gray-100 pt-4 text-xs text-gray-500 dark:border-gray-800 dark:text-gray-400">
                    Este servidor no tiene tarjeta gráfica (GPU), y Fronda no la necesita: no hay nada que medir ahí.
                </p>
            </div>

            <div class="{{ $card }}">
                <h2 class="{{ $title }}">Por empresa</h2>
                <p class="{{ $hint }}">Lo que ocupan sus archivos y lo que su gente le pidió al servidor.</p>
                <div class="-mx-5 mt-4 overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="border-y border-gray-200 bg-gray-50 text-xs text-gray-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                            <tr>
                                <th class="px-5 py-2 text-left font-semibold">Empresa</th>
                                <th class="px-3 py-2 text-right font-semibold">Archivos</th>
                                <th class="px-3 py-2 text-right font-semibold">Personas</th>
                                <th class="px-5 py-2 text-right font-semibold">Procesador</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($companies as $company)
                                <tr class="border-b border-gray-100 last:border-0 dark:border-gray-800">
                                    <td class="px-5 py-3 font-medium text-gray-900 dark:text-white">{{ $company['name'] }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums text-gray-700 dark:text-gray-300">
                                        {{ ServerUnits::bytes($company['bytes']) }}
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ number_format($company['files'], 0, ',', '.') }} {{ $company['files'] === 1 ? 'archivo' : 'archivos' }}</span>
                                    </td>
                                    <td class="px-3 py-3 text-right tabular-nums text-gray-700 dark:text-gray-300">{{ $company['people'] }}</td>
                                    <td class="whitespace-nowrap px-5 py-3 text-right tabular-nums text-gray-700 dark:text-gray-300">
                                        {{ ServerUnits::seconds($company['cpu_seconds']) }}
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ number_format($company['requests'], 0, ',', '.') }} {{ $company['requests'] === 1 ? 'solicitud' : 'solicitudes' }}</span>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="px-5 py-6 text-center text-gray-500 dark:text-gray-400">Todavía no hay uso registrado.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        {{ $this->table }}
    @endif

</x-filament-panels::page>
