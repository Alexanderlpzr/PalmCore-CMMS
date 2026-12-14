{{--
    El buscador del menú y el botón que lo pliega (2026-12-14). Plegar estaba en la barra de
    arriba, al lado del logo, y no se entendía que era del menú; menu-buscador.css esconde ese
    en computador. En el celular no hay qué plegar: el de arriba abre y cierra el menú.

    Busca en las mismas opciones que ya están pintadas: no
    pregunta al servidor ni puede mostrar algo que la persona no tenga en su menú. Mientras hay
    algo escrito, los resultados ocupan el lugar de los módulos (menu-buscador.css).

    Va debajo de la empresa, fuera del <nav>: en el celular, el menú al abrirse pone el cursor
    en lo primero del <nav>, y con el buscador ahí saltaría el teclado.
--}}
<script>
    window.frondaBuscadorMenu ??= (palabrasDe) => ({
        busqueda: '',
        resultados: [],
        elegido: 0,

        init() {
            this.$watch('busqueda', () => this.buscar())
        },

        simple: (texto) => texto.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim(),

        // Cada palabra tiene que estar en el nombre, en el módulo o en como le dice la gente.
        // Primero las que empiezan así, luego las que la gente llama así («ot»), luego las que lo
        // llevan en el nombre.
        buscar() {
            const palabras = this.simple(this.busqueda).split(/\s+/).filter(Boolean)

            this.elegido = 0
            this.resultados = palabras.length === 0 ? [] : [...this.$root.closest('.fi-sidebar').querySelectorAll('.fi-sidebar-nav :is(.fi-sidebar-item-btn, .fronda-menu-acceso > a)')]
                .map((enlace) => {
                    const nombre = (enlace.querySelector('.fi-sidebar-item-label') ?? enlace).textContent.trim()
                    const modulo = enlace.closest('.fi-sidebar-group')?.dataset.groupLabel ?? ''
                    const buscable = this.simple(nombre)

                    return {
                        nombre,
                        modulo: modulo === nombre ? '' : modulo,
                        url: enlace.href,
                        todo: this.simple(`${nombre} ${modulo} ${palabrasDe[nombre] ?? ''}`),
                        puesto: [
                            buscable.startsWith(palabras[0]),
                            this.simple(palabrasDe[nombre] ?? '').split(' ').includes(palabras[0]),
                            buscable.includes(palabras[0]),
                            true,
                        ].indexOf(true),
                    }
                })
                .filter((opcion) => palabras.every((palabra) => opcion.todo.includes(palabra)))
                .sort((a, b) => a.puesto - b.puesto)
        },

        mover(paso) {
            if (this.resultados.length === 0) {
                return
            }

            this.elegido = (this.elegido + paso + this.resultados.length) % this.resultados.length
            this.$nextTick(() => this.$refs.resultados.querySelector('.fi-active')?.scrollIntoView({ block: 'nearest' }))
        },

        // Como un clic de verdad, para que salga la barra de carga.
        abrirElegido() {
            this.$refs.resultados.querySelectorAll('a')[this.elegido]?.click()
        },

        // Escape limpia lo escrito; sin nada escrito, en el celular cierra el menú como siempre.
        limpiar(evento) {
            if (this.busqueda !== '') {
                evento.stopPropagation()
                this.busqueda = ''
            }
        },

        // Con el menú plegado a iconos: lo abre y deja el cursor listo.
        abrir() {
            this.$store.sidebar.open()
            this.$nextTick(() => this.$refs.campo.focus())
        },
    })
</script>

<div
    x-data="frondaBuscadorMenu(@js($palabras, JSON_FORCE_OBJECT))"
    x-bind:class="{ 'fronda-buscando': $store.sidebar.isOpen && busqueda.trim() !== '' }"
    class="fronda-buscador"
>
    <div class="fronda-buscador-fila">
        <label x-show="$store.sidebar.isOpen" class="fronda-buscador-caja">
            {{ \Filament\Support\generate_icon_html(\Filament\Support\Icons\Heroicon::OutlinedMagnifyingGlass) }}
            <input
                x-ref="campo"
                x-model="busqueda"
                x-on:keydown.arrow-down.prevent="mover(1)"
                x-on:keydown.arrow-up.prevent="mover(-1)"
                x-on:keydown.enter.prevent="abrirElegido()"
                x-on:keydown.escape="limpiar($event)"
                type="search"
                placeholder="Buscar en el menú"
                aria-label="Buscar en el menú"
                autocomplete="off"
                spellcheck="false"
            />
        </label>

        <button
            type="button"
            x-on:click="$store.sidebar.isOpen ? $store.sidebar.close() : $store.sidebar.open()"
            x-bind:aria-expanded="$store.sidebar.isOpen"
            x-bind:aria-label="$store.sidebar.isOpen ? 'Plegar el menú' : 'Abrir el menú'"
            x-data
            x-tooltip="{ content: $store.sidebar.isOpen ? 'Plegar el menú' : 'Abrir el menú', placement: 'right', theme: $store.theme }"
            aria-controls="fi-main-sidebar"
            class="fronda-plegar"
        >
            {{-- El menú en miniatura: la barrita se encoge y se estira con él. --}}
            <span aria-hidden="true" class="fronda-plegar-marco"><span class="fronda-plegar-barra"></span></span>
        </button>
    </div>

    <button
        type="button"
        x-cloak
        x-show="! $store.sidebar.isOpen"
        x-data="filamentSidebarTooltip"
        x-tooltip="getTooltip({ content: 'Buscar en el menú', allowHTML: false })"
        x-on:click="abrir()"
        aria-label="Buscar en el menú"
        class="fi-sidebar-group-dropdown-trigger-btn fronda-buscador-icono"
    >
        {{ \Filament\Support\generate_icon_html(\Filament\Support\Icons\Heroicon::OutlinedMagnifyingGlass, size: \Filament\Support\Enums\IconSize::Large) }}
    </button>

    <div x-cloak x-show="$store.sidebar.isOpen && busqueda.trim() !== ''" class="fronda-resultados" aria-live="polite">
        <ul x-ref="resultados">
            <template x-for="(opcion, indice) in resultados" x-bind:key="opcion.url">
                <li class="fi-sidebar-item fi-sidebar-item-has-url" x-bind:class="{ 'fi-active': indice === elegido }" x-on:mousemove="elegido = indice">
                    <a x-bind:href="opcion.url" class="fi-sidebar-item-btn">
                        <span class="fi-sidebar-item-label">
                            <span x-text="opcion.nombre"></span>
                            <small x-show="opcion.modulo" x-text="opcion.modulo"></small>
                        </span>
                    </a>
                </li>
            </template>
        </ul>
        <p x-show="resultados.length === 0">Nada con ese nombre. Pruebe con otra palabra.</p>
    </div>
</div>
