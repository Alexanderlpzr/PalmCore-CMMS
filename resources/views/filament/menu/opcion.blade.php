{{--
    Una pantalla del menú. La estrella va fuera del enlace para que marcarla no abra la pantalla;
    la atiende el menú entero (frondaMenu), también en las copias que pasan a Favoritos.
--}}
<li
    data-pantalla="{{ $opcion['key'] }}"
    @if ($opcion['keywords'] !== '') data-palabras="{{ $opcion['keywords'] }}" @endif
    style="--orden: {{ min($orden, 10) }}"
    @class(['fi-sidebar-item fi-sidebar-item-has-url fronda-opcion', 'fi-active' => $opcion['active'], 'fronda-opcion-sola' => $sola])
>
    <a
        {{ \Filament\Support\generate_href_html($opcion['url'], $opcion['new_tab']) }}
        @if ($opcion['active']) aria-current="page" @endif
        @if ($sola)
            x-data="filamentSidebarTooltip"
            x-tooltip="getTooltip({ content: @js($opcion['label']), allowHTML: false })"
            x-bind:aria-label="$store.sidebar.isOpen ? null : @js($opcion['label'])"
        @endif
        class="fi-sidebar-item-btn"
    >
        @if ($sola)
            {{ \Filament\Support\generate_icon_html($icono ?? $opcion['icon'], size: \Filament\Support\Enums\IconSize::Large) }}
        @endif

        <span class="fi-sidebar-item-label">{{ $opcion['label'] }}</span>

        @if ($opcion['badge'] !== null)
            <span class="fronda-numero" data-color="{{ $opcion['color'] }}">{{ $opcion['badge'] }}</span>
        @endif
    </a>

    @if ($favorita !== null)
        <button
            type="button"
            class="fronda-estrella"
            data-estrella
            aria-pressed="{{ $favorita ? 'true' : 'false' }}"
            aria-label="Favorito: {{ $opcion['label'] }}"
            title="{{ $favorita ? 'Quitar de favoritos' : 'Agregar a favoritos' }}"
        >
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M11.48 3.5a.56.56 0 0 1 1.04 0l2.12 5.11a.56.56 0 0 0 .48.35l5.52.44c.5.04.7.66.32.99l-4.2 3.6a.56.56 0 0 0-.19.56l1.29 5.38a.56.56 0 0 1-.84.61l-4.73-2.88a.56.56 0 0 0-.58 0l-4.73 2.88a.56.56 0 0 1-.84-.61l1.29-5.38a.56.56 0 0 0-.19-.56l-4.2-3.6a.56.56 0 0 1 .32-.99l5.52-.44a.56.56 0 0 0 .48-.35l2.12-5.11Z" /></svg>
        </button>
    @endif
</li>
