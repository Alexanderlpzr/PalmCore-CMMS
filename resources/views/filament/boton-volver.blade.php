@php
    /** @var array{usuario: string, titulo: string, destino: string, destinoTitulo: string, portada: bool, formulario: bool} $volver */
@endphp

{{--
    «Volver», en el mismo sitio de todas las pantallas. Lleva a la pantalla de donde venía
    la persona, con los filtros, la página y la pestaña como los dejó; si llegó por un
    enlace directo, al listado de la ficha o a su portada (App\Support\BackNavigation).

    El recorrido se guarda en la pestaña del navegador, no en el historial: con «atrás» del
    navegador, después de guardar un formulario se volvía al formulario, y entre la ficha y
    su edición se quedaba dando vueltas. Aquí los formularios que ya se pasaron no cuentan,
    y volver a una pantalla por la que ya se pasó recorta el camino en vez de alargarlo.

    wire:ignore: el texto lo completa el navegador y Livewire no debe reponerlo. El script
    va pegado al botón para que el texto correcto esté desde que se pinta.
--}}
<nav class="fronda-volver" aria-label="Volver" wire:ignore data-volver="{{ json_encode($volver) }}" @if ($volver['portada']) hidden @endif>
    <a href="{{ $volver['destino'] }}" title="Volver a {{ $volver['destinoTitulo'] }}">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 18l-6-6 6-6" /></svg>
        <span>Volver a {{ $volver['destinoTitulo'] }}</span>
    </a>
</nav>
<script>
    (() => {
        const barra = document.currentScript.previousElementSibling;
        const actual = JSON.parse(barra.dataset.volver);
        const ruta = location.pathname;
        const LLAVE = 'fronda.volver';
        // Con estos en la dirección, al volver se abriría otra vez la ventana que se cerró.
        const DE_VENTANA = ['action', 'actionArguments', 'actionContext', 'actionComponent', 'tableAction', 'tableActionRecord', 'tableActionArguments'];

        const direccion = () => {
            const url = new URL(location.href);
            DE_VENTANA.forEach((parametro) => url.searchParams.delete(parametro));

            return url.pathname + url.search;
        };

        const leer = () => {
            try {
                const guardado = JSON.parse(sessionStorage.getItem(LLAVE));

                // Otra persona en la misma pestaña (o el superadministrador entrando como
                // alguien) empieza de cero: el camino del anterior no es suyo.
                return guardado?.usuario === actual.usuario ? guardado.camino : [];
            } catch {
                return [];
            }
        };

        const guardar = () => {
            try {
                sessionStorage.setItem(LLAVE, JSON.stringify({ usuario: actual.usuario, camino }));
            } catch {
                // Sin almacenamiento, el botón lleva al listado o a la portada.
            }
        };

        let camino = actual.portada ? [] : leer();
        const yaPaso = camino.findIndex((pantalla) => pantalla.ruta === ruta);

        if (yaPaso >= 0) {
            camino = camino.slice(0, yaPaso);
        } else {
            // Lo que se deja atrás para siempre: el formulario ya guardado, y la ficha
            // cuando se abre su propio listado.
            while (camino.length && (camino.at(-1).formulario || camino.at(-1).listado === ruta)) {
                camino.pop();
            }
        }

        const anterior = camino.at(-1);

        if (anterior) {
            const enlace = barra.querySelector('a');
            enlace.href = anterior.direccion;
            enlace.title = `Volver a ${anterior.titulo}`;
            enlace.querySelector('span').textContent = enlace.title;
        }

        const pantalla = {
            ruta,
            direccion: direccion(),
            titulo: actual.titulo,
            listado: new URL(actual.destino, location.href).pathname,
            formulario: actual.formulario,
        };

        camino = [...camino, pantalla].slice(-30);
        guardar();

        // Al salir, los filtros y la pestaña como quedaron; y al regresar con la flecha del
        // navegador, que recupera la página sin volver a ejecutarla, el camino de entonces.
        window.addEventListener('pagehide', () => {
            pantalla.direccion = direccion();
            guardar();
        });
        window.addEventListener('pageshow', (evento) => evento.persisted && guardar());
    })();
</script>
