{{--
    La barra lateral del panel de la planta (2026-12-13). Reemplaza la vista de Filament
    (filament-panels::livewire.sidebar) y conserva sus clases y su estado ($store.sidebar), así
    que el botón de plegar, el celular y los temas siguen siendo los suyos.

    Todo sale ya pintado del servidor —secciones, lo abierto, lo activo—; el navegador solo abre,
    pliega, busca y mueve la estrella. Por eso no parpadea al pasar de una pantalla a otra.
--}}
@php
    use Filament\Support\Enums\IconSize;
    use Filament\Support\Facades\FilamentView;
    use Filament\Support\Icons\Heroicon;
    use Filament\View\PanelsRenderHook;

    use function Filament\Support\generate_icon_html;

    $favoritas = array_column($menu['favorites'], 'key');
@endphp

<div>
    <div
        x-data="filamentSidebar({ hasTopNavigation: false, isSidebarCollapsibleOnDesktop: true, isSidebarFullyCollapsibleOnDesktop: false })"
        x-bind:class="{ 'fi-sidebar-open': $store.sidebar.isOpen }"
        x-bind:inert="isHidden"
        x-effect="focusInitialNavigation()"
        x-on:keydown.tab="handleTab($event)"
        x-on:keydown.escape.document="handleEscape($event)"
        id="fi-main-sidebar"
        class="fi-sidebar fi-main-sidebar"
    >
        <script>
            // Abierta o plegada, como la dejó este navegador, antes de que arranque Alpine: sin
            // esto la barra aparecía vacía un instante en cada pantalla.
            if (matchMedia('(min-width: 64rem)').matches && localStorage.getItem('filament:sidebar:desktop_open') !== 'false') {
                document.currentScript.parentElement.classList.add('fi-sidebar-open')
            }

            window.frondaMenu ??= () => ({
                busqueda: '',
                resultados: [],
                elegido: 0,

                init() {
                    this.$watch('busqueda', () => this.buscar())
                },

                simple: (texto) => texto.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim(),

                // Cada palabra tiene que estar en el nombre, en el módulo o en como le dice la
                // gente. Primero las que empiezan así, después las que lo llevan en el nombre.
                buscar() {
                    const palabras = this.simple(this.busqueda).split(/\s+/).filter(Boolean)

                    this.elegido = 0
                    this.resultados = palabras.length === 0 ? [] : [...this.$refs.menu.querySelectorAll('[data-pantalla]')]
                        .filter((opcion) => ! opcion.closest('[data-favoritos]'))
                        .map((opcion) => {
                            const enlace = opcion.querySelector('a')
                            const nombre = opcion.querySelector('.fi-sidebar-item-label').textContent.trim()
                            const modulo = opcion.closest('[data-modulo]')?.dataset.modulo ?? ''

                            return {
                                nombre,
                                modulo: modulo === nombre ? '' : modulo,
                                url: enlace.href,
                                numero: opcion.querySelector('.fronda-numero')?.textContent.trim() ?? '',
                                buscable: this.simple(nombre),
                                todo: this.simple(`${nombre} ${modulo} ${opcion.dataset.palabras ?? ''}`),
                            }
                        })
                        .filter((opcion) => palabras.every((palabra) => opcion.todo.includes(palabra)))
                        .map((opcion) => ({
                            ...opcion,
                            puesto: opcion.buscable.startsWith(palabras[0]) ? 0 : (opcion.buscable.includes(palabras[0]) ? 1 : 2),
                        }))
                        .sort((a, b) => a.puesto - b.puesto)
                },

                mover(paso) {
                    if (this.resultados.length === 0) {
                        return
                    }

                    this.elegido = (this.elegido + paso + this.resultados.length) % this.resultados.length
                    this.$nextTick(() => this.$refs.resultados.querySelector('.fronda-elegido')?.scrollIntoView({ block: 'nearest' }))
                },

                abrirElegido() {
                    // Como un clic de verdad, para que salga la barra de carga.
                    this.$refs.resultados.querySelectorAll('a')[this.elegido]?.click()
                },

                alEscape(evento) {
                    if (this.busqueda !== '') {
                        evento.stopPropagation()
                        this.busqueda = ''
                    }
                },

                // Desde los iconos: abre la barra y deja el cursor en el buscador.
                abrirBuscador() {
                    this.$store.sidebar.open()
                    this.$nextTick(() => this.$refs.buscador.focus())
                },

                alClic(evento) {
                    const estrella = evento.target.closest('[data-estrella]')

                    if (estrella) {
                        this.marcar(estrella.closest('[data-pantalla]').dataset.pantalla)

                        return
                    }

                    const titulo = evento.target.closest('[data-titulo]')

                    if (titulo) {
                        const modulo = titulo.closest('[data-modulo]')
                        const abierto = ! modulo.classList.toggle('fi-collapsed')

                        modulo.classList.toggle('fronda-entrando', abierto)
                        titulo.setAttribute('aria-expanded', abierto)

                        return
                    }

                    if (evento.target.closest('a[href]') && this.$store.sidebar.isMobile) {
                        this.$store.sidebar.close()
                    }
                },

                async marcar(pantalla) {
                    this.moverEstrella(pantalla)

                    try {
                        await this.$wire.alternarFavorito(pantalla)
                    } catch (error) {
                        this.moverEstrella(pantalla)
                    }
                },

                moverEstrella(pantalla) {
                    const propias = [...this.$refs.menu.querySelectorAll('[data-pantalla]')].filter((opcion) => opcion.dataset.pantalla === pantalla)
                    const favorita = propias.find((opcion) => opcion.closest('[data-favoritos]'))
                    const original = propias.find((opcion) => opcion !== favorita)
                    const estrella = original.querySelector('[data-estrella]')

                    estrella.setAttribute('aria-pressed', ! favorita)
                    estrella.title = favorita ? 'Agregar a favoritos' : 'Quitar de favoritos'

                    if (favorita) {
                        favorita.remove()

                        return
                    }

                    const copia = original.cloneNode(true)

                    copia.classList.add('fronda-recien-marcada')
                    this.$refs.favoritos.append(copia)
                },
            })
        </script>

        {{ FilamentView::renderHook(PanelsRenderHook::SIDEBAR_START) }}

        <div class="fi-sidebar-header-ctn">
            <header class="fi-sidebar-header">
                {{ FilamentView::renderHook(PanelsRenderHook::SIDEBAR_LOGO_BEFORE) }}

                <div class="fi-sidebar-header-logo-ctn">
                    @if ($inicio = filament()->getHomeUrl())
                        <a {{ \Filament\Support\generate_href_html($inicio) }}>
                            <x-filament-panels::logo />
                        </a>
                    @else
                        <x-filament-panels::logo />
                    @endif
                </div>

                {{ FilamentView::renderHook(PanelsRenderHook::SIDEBAR_LOGO_AFTER) }}
            </header>
        </div>

        @if (filament()->hasTenancy() && filament()->hasTenantMenu())
            <div class="fi-sidebar-header-controls">
                <x-filament-panels::tenant-menu />
            </div>
        @endif

        <div x-data="frondaMenu()" class="fronda-menu">
            {{-- Fuera del <nav>: en el celular, el menú al abrirse pone el cursor en lo primero del
                 <nav>, y con el buscador ahí saltaba el teclado. --}}
            <div class="fronda-buscador">
                <label class="fronda-solo-abierta fronda-buscador-caja">
                    {{ generate_icon_html(Heroicon::OutlinedMagnifyingGlass) }}
                    <input
                        x-ref="buscador"
                        x-model="busqueda"
                        x-on:keydown.arrow-down.prevent="mover(1)"
                        x-on:keydown.arrow-up.prevent="mover(-1)"
                        x-on:keydown.enter.prevent="abrirElegido()"
                        x-on:keydown.escape="alEscape($event)"
                        type="search"
                        placeholder="Buscar en el menú"
                        aria-label="Buscar en el menú"
                        autocomplete="off"
                        spellcheck="false"
                    />
                </label>

                <button
                    type="button"
                    x-data="filamentSidebarTooltip"
                    x-tooltip="getTooltip({ content: 'Buscar en el menú', allowHTML: false })"
                    x-on:click="abrirBuscador()"
                    aria-label="Buscar en el menú"
                    class="fronda-solo-plegada fronda-icono"
                >
                    {{ generate_icon_html(Heroicon::OutlinedMagnifyingGlass, size: IconSize::Large) }}
                </button>
            </div>

            <nav aria-label="{{ __('filament-panels::layout.navigation.label') }}" class="fronda-nav">
                <div x-cloak x-show="busqueda.trim() !== ''" class="fronda-resultados" aria-live="polite">
                    <ul x-ref="resultados">
                        <template x-for="(opcion, indice) in resultados" x-bind:key="opcion.url">
                            <li class="fi-sidebar-item fi-sidebar-item-has-url" x-bind:class="{ 'fronda-elegido': indice === elegido }" x-on:mouseenter="elegido = indice">
                                <a x-bind:href="opcion.url" class="fi-sidebar-item-btn">
                                    <span class="fi-sidebar-item-label">
                                        <span x-text="opcion.nombre"></span>
                                        <small x-show="opcion.modulo" x-text="opcion.modulo"></small>
                                    </span>
                                    <span x-show="opcion.numero" x-text="opcion.numero" class="fronda-numero"></span>
                                </a>
                            </li>
                        </template>
                    </ul>
                    <p x-show="resultados.length === 0">Nada con ese nombre. Pruebe con otra palabra.</p>
                </div>

                <div x-ref="menu" x-show="busqueda.trim() === ''" x-on:click="alClic($event)" class="fronda-menu-todo">
                    {{ FilamentView::renderHook(PanelsRenderHook::SIDEBAR_NAV_START) }}

                    @if ($menu['loose'] !== [])
                        <ul class="fronda-sueltas">
                            @foreach ($menu['loose'] as $opcion)
                                @include('filament.menu.opcion', ['opcion' => $opcion, 'favorita' => null, 'icono' => null, 'sola' => true, 'orden' => 0])
                            @endforeach
                        </ul>
                    @endif

                    <section data-favoritos aria-label="Favoritos" @class(['fronda-seccion fronda-favoritos', 'fronda-menu-corto' => $menu['short']])>
                        <h2 class="fronda-seccion-titulo fronda-solo-abierta">Favoritos</h2>

                        <ul x-ref="favoritos" class="fronda-solo-abierta">
                            @foreach ($menu['favorites'] as $opcion)
                                @include('filament.menu.opcion', ['opcion' => $opcion, 'favorita' => true, 'icono' => null, 'sola' => false, 'orden' => 0])
                            @endforeach
                        </ul>

                        <p class="fronda-solo-abierta fronda-favoritos-vacio">Marque con la estrella lo que usa a diario y le quedará aquí.</p>

                        <button
                            type="button"
                            x-data="filamentSidebarTooltip"
                            x-tooltip="getTooltip({ content: 'Favoritos', allowHTML: false })"
                            x-on:click.stop="$store.sidebar.open()"
                            aria-label="Favoritos"
                            class="fronda-solo-plegada fronda-icono"
                        >
                            {{ generate_icon_html(Heroicon::OutlinedStar, size: IconSize::Large) }}
                        </button>
                    </section>

                    @foreach ($menu['sections'] as $seccion => $modulos)
                        <section aria-label="{{ $seccion }}" class="fronda-seccion">
                            <h2 class="fronda-seccion-titulo"><span class="fronda-solo-abierta">{{ $seccion }}</span></h2>

                            <ul class="fi-sidebar-nav-groups">
                                @foreach ($modulos as $modulo)
                                    @if ($modulo['direct'])
                                        @include('filament.menu.opcion', ['opcion' => $modulo['options'][0], 'favorita' => null, 'icono' => $modulo['icon'], 'sola' => true, 'orden' => 0])
                                        @continue
                                    @endif

                                    @php
                                        $id = 'fronda-modulo-'.\Illuminate\Support\Str::slug($modulo['label']);
                                        $etapas = collect($modulo['options'])->groupBy(fn (array $opcion): string => $opcion['stage'] ?? '');
                                        $orden = 0;
                                    @endphp

                                    <li
                                        data-modulo="{{ $modulo['label'] }}"
                                        @class(['fi-sidebar-group fi-collapsible', 'fi-active' => $modulo['active'], 'fi-collapsed' => ! $modulo['open']])
                                    >
                                        <button type="button" data-titulo aria-expanded="{{ $modulo['open'] ? 'true' : 'false' }}" aria-controls="{{ $id }}" class="fi-sidebar-group-btn fronda-solo-abierta">
                                            {{ generate_icon_html($modulo['icon'], size: IconSize::Large) }}
                                            <span class="fi-sidebar-group-label">{{ $modulo['label'] }}</span>
                                            @if ($modulo['count'] > 0)
                                                <span class="fronda-numero fronda-numero-modulo" data-color="{{ $modulo['color'] }}" title="Pendientes en este módulo">{{ $modulo['count'] }}</span>
                                            @endif
                                            <svg viewBox="0 0 20 20" aria-hidden="true" class="fronda-flecha"><path d="M5.5 7.75 10 12.25l4.5-4.5" /></svg>
                                        </button>

                                        <div class="fronda-solo-plegada">
                                            <x-filament::dropdown placement="right-start" max-height="85vh" shift teleport>
                                                <x-slot name="trigger">
                                                    <button
                                                        type="button"
                                                        aria-label="{{ $modulo['label'] }}{{ $modulo['count'] > 0 ? ': '.$modulo['count'].' pendientes' : '' }}"
                                                        x-data="filamentSidebarTooltip"
                                                        x-tooltip="getTooltip({ content: @js($modulo['label']), allowHTML: false })"
                                                        class="fi-sidebar-group-dropdown-trigger-btn fronda-icono"
                                                    >
                                                        {{ generate_icon_html($modulo['icon'], size: IconSize::Large) }}
                                                        @if ($modulo['count'] > 0)
                                                            <span class="fronda-numero" data-color="{{ $modulo['color'] }}">{{ $modulo['count'] > 99 ? '99+' : $modulo['count'] }}</span>
                                                        @endif
                                                    </button>
                                                </x-slot>

                                                <x-filament::dropdown.header>{{ $modulo['label'] }}</x-filament::dropdown.header>

                                                @foreach ($etapas as $opciones)
                                                    <x-filament::dropdown.list>
                                                        @foreach ($opciones as $opcion)
                                                            <x-filament::dropdown.list.item
                                                                tag="a"
                                                                :href="$opcion['url']"
                                                                :target="$opcion['new_tab'] ? '_blank' : null"
                                                                :badge="$opcion['badge']"
                                                                :badge-color="$opcion['color'] ?? 'primary'"
                                                                :color="$opcion['active'] ? 'primary' : 'gray'"
                                                                :aria-current="$opcion['active'] ? 'page' : null"
                                                            >
                                                                {{ $opcion['label'] }}
                                                            </x-filament::dropdown.list.item>
                                                        @endforeach
                                                    </x-filament::dropdown.list>
                                                @endforeach
                                            </x-filament::dropdown>
                                        </div>

                                        <div id="{{ $id }}" class="fronda-solo-abierta fronda-modulo-opciones">
                                            <ul class="fi-sidebar-group-items">
                                                @foreach ($etapas as $etapa => $opciones)
                                                    @if ($etapa !== '' && $etapas->count() > 1)
                                                        <li class="fronda-etapa" style="--orden: {{ min($orden, 10) }}">{{ $etapa }}</li>
                                                    @endif

                                                    @foreach ($opciones as $opcion)
                                                        @include('filament.menu.opcion', ['opcion' => $opcion, 'favorita' => in_array($opcion['key'], $favoritas, true), 'icono' => null, 'sola' => false, 'orden' => $orden++])
                                                    @endforeach
                                                @endforeach
                                            </ul>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endforeach

                    {{ FilamentView::renderHook(PanelsRenderHook::SIDEBAR_NAV_END) }}
                </div>

                <script>
                    // El menú arranca arriba; baja solo si la pantalla en uso no alcanza a verse.
                    (() => {
                        const menu = document.currentScript.parentElement
                        const activa = menu.querySelector('.fronda-opcion.fi-active')
                        const sobra = activa ? activa.getBoundingClientRect().bottom - menu.getBoundingClientRect().bottom : 0

                        if (sobra > 0) {
                            menu.scrollTop = sobra + menu.clientHeight / 2
                        }
                    })()
                </script>
            </nav>
        </div>

        {{ FilamentView::renderHook(PanelsRenderHook::SIDEBAR_FOOTER) }}
    </div>

    <x-filament-actions::modals />
</div>
