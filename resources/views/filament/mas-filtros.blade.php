{{--
    El botón que abre el resto de los filtros en el celular (2026-12-13). Quedan a la vista los
    dos primeros; los demás ocupaban media pantalla antes del primer renglón. En el computador
    no sale, ni en una tabla con dos filtros o menos: lo decide listas-en-el-celular.css.

    Lo abierto se anota en <html> y no en la tabla, porque Livewire la vuelve a pintar con cada
    filtro y lo cerraría.
--}}
<button
    type="button"
    class="fronda-mas-filtros"
    x-data="{ abierto: document.documentElement.classList.contains('fronda-filtros-abiertos') }"
    x-on:click="abierto = document.documentElement.classList.toggle('fronda-filtros-abiertos')"
    x-bind:aria-expanded="abierto"
    aria-expanded="false"
>
    {{ \Filament\Support\generate_icon_html(\Filament\Support\Icons\Heroicon::OutlinedFunnel) }}
    <span x-text="abierto ? 'Menos filtros' : 'Más filtros'">Más filtros</span>
</button>
