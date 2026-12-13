@php
    $tabs = [];

    // El Control de Mantenimiento es la vista principal: va primero.
    if ($this->controlTabVisible()) {
        $tabs['control'] = [
            'label' => 'Control de Mantenimiento',
            'icon' => 'heroicon-m-wrench-screwdriver',
        ];
    }

    $tabs['diario'] = [
        'label' => 'Registro Diario',
        'icon' => 'heroicon-m-calendar-days',
    ];

    $tabs['semanal'] = [
        'label' => 'Registro Semanal',
        'icon' => 'heroicon-m-calendar',
    ];

    $tabs['horas'] = [
        'label' => 'Horas Trabajadas',
        'icon' => 'heroicon-m-clock',
    ];
@endphp

<x-filament-panels::page>
    {{-- Pestañas: un solo lugar para todo lo de horómetros --}}
    <div class="flex flex-wrap gap-2">
        @foreach ($tabs as $key => $t)
            <button
                type="button"
                wire:click="selectTab('{{ $key }}')"
                @class([
                    'inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold transition',
                    'bg-primary-600 text-white shadow-sm' => $tab === $key,
                    'bg-white text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10' => $tab !== $key,
                ])
            >
                <x-filament::icon :icon="$t['icon']" class="h-4 w-4" />
                {{ $t['label'] }}
            </button>
        @endforeach
    </div>

    @if ($this->onControlTab())
        @include('filament.resources.meter-readings.partials.maintenance-control', ['groups' => $this->controlGroups()])
    @elseif ($tab === 'horas')
        @include('filament.resources.meter-readings.partials.worked-hours', $this->workedHoursReport())
    @else
        {{-- Sub-vista: capturar la ronda del período (cómoda) o la cuadrícula de varios
             días (para revisar y corregir). --}}
        <div class="inline-flex rounded-lg bg-gray-100 p-0.5 dark:bg-white/5">
            @foreach (['lista' => ['Capturar', 'heroicon-m-pencil-square'], 'cuadricula' => ['Cuadrícula', 'heroicon-m-table-cells']] as $key => $opt)
                <button
                    type="button"
                    wire:click="setRoundView('{{ $key }}')"
                    @class([
                        'inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition',
                        'bg-white text-gray-900 shadow-sm dark:bg-white/10 dark:text-white' => $roundView === $key,
                        'text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200' => $roundView !== $key,
                    ])
                >
                    <x-filament::icon :icon="$opt[1]" class="h-4 w-4" />
                    {{ $opt[0] }}
                </button>
            @endforeach
        </div>

        @if ($roundView === 'cuadricula')
            @include('filament.resources.meter-readings.partials.matrix', $this->getMatrixData())
        @else
            @include('filament.resources.meter-readings.partials.round', $this->getRoundData())
        @endif
    @endif

    {{-- La página es HasTable, pero ninguna pestaña renderiza {{ $this->table }}, así
         que <x-filament-panels::page> no aporta el contenedor de modales. Sin esto los
         modales de las acciones del encabezado —Configurar equipos, Agregar tarea,
         Registrar ronda, Registrar lectura— se montan pero no tienen dónde aparecer. --}}
    <x-filament-actions::modals />
</x-filament-panels::page>
