{{--
    En qué se reparte un total: un renglón por parte, de mayor a menor, con su cifra y una
    barra del tamaño que le toca. Las barras van todas del mismo color: lo que se compara es
    el largo, y el nombre ya dice cuál es cuál.

    Cada renglón: label, value (ya escrito), percent y description (opcional).
--}}
@props(['rows', 'empty' => 'Todavía no hay datos.'])

<ul {{ $attributes->class('space-y-4') }}>
    @forelse ($rows as $row)
        <li>
            <div class="flex items-baseline justify-between gap-4">
                <p class="min-w-0 text-sm font-medium text-gray-900 dark:text-white">{{ $row['label'] }}</p>
                <p class="shrink-0 whitespace-nowrap text-sm tabular-nums text-gray-900 dark:text-white">
                    <span class="font-semibold">{{ $row['value'] }}</span>
                    <span class="ml-1 inline-block w-12 text-right text-gray-500 dark:text-gray-400">{{ $row['percent'] > 0 && $row['percent'] < 1 ? '< 1' : (int) round($row['percent']) }} %</span>
                </p>
            </div>
            {{-- No es x-fronda.progress: el petróleo de la plataforma, de noche, se pierde en el fondo. --}}
            <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                <div class="h-full rounded-full bg-primary-600 dark:bg-primary-400" style="width: {{ round(max(0, min(100, $row['percent'])), 1) }}%"></div>
            </div>
            @if ($row['description'] ?? null)
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $row['description'] }}</p>
            @endif
        </li>
    @empty
        <li class="text-sm text-gray-500 dark:text-gray-400">{{ $empty }}</li>
    @endforelse
</ul>
