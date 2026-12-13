{{--
    Un acceso suelto del menú: la puerta y el panel de plataforma. Con el menú plegado queda
    solo el icono y el nombre sale al pasar el mouse, igual que en los módulos.
--}}
<div class="fronda-menu-acceso px-2 pb-2">
    <a
        href="{{ $url }}"
        x-data="filamentSidebarTooltip"
        x-tooltip="getTooltip({ content: @js($label), allowHTML: false })"
        x-bind:aria-label="$store.sidebar.isOpen ? null : @js($label)"
        class="flex items-center justify-center gap-2 rounded-lg transition {{ $class }}"
    >
        {{ \Filament\Support\generate_icon_html($icon) }}
        <span x-show="$store.sidebar.isOpen">{{ $label }}</span>
    </a>
</div>
