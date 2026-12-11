@php
    $meses = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
    $tn = fn (float $valor): string => $valor == 0 ? '—' : number_format($valor, 2, ',', '.');
    $celda = 'px-2 py-1.5 text-right tabular-nums whitespace-nowrap';
@endphp

<x-filament-widgets::widget>
    <x-filament::section compact>
        <x-slot name="heading">Palmiste mes a mes · {{ $year }}</x-slot>
        <x-slot name="description">Toneladas por fecha de cargue, como el resumen de la hoja «Almendra y PKO».</x-slot>
        <x-slot name="afterHeader">
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="year" aria-label="Año">
                    @foreach ($this->years() as $opcion)
                        <option value="{{ $opcion }}">{{ $opcion }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </x-slot>

        <div class="overflow-x-auto -mx-2 px-2">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-white/10 text-gray-500 dark:text-gray-400">
                        <th class="px-2 py-1.5 text-left font-medium">Concepto</th>
                        @foreach ($meses as $mes)
                            <th class="{{ $celda }} font-medium">{{ $mes }}</th>
                        @endforeach
                        <th class="{{ $celda }} font-semibold text-gray-950 dark:text-white border-l border-gray-200 dark:border-white/10">Total</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($this->rows() as $fila)
                        <tr>
                            <td class="px-2 py-1.5 whitespace-nowrap">
                                <span class="font-medium text-gray-950 dark:text-white">{{ $fila['label'] }}</span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $fila['hint'] }}</span>
                            </td>
                            @foreach ($fila['months'] as $valor)
                                <td @class([$celda, 'text-gray-400 dark:text-gray-500' => $valor == 0])>{{ $tn($valor) }}</td>
                            @endforeach
                            <td class="{{ $celda }} font-semibold text-gray-950 dark:text-white border-l border-gray-200 dark:border-white/10">{{ $tn($fila['total']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
