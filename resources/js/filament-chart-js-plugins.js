import { ArcElement, BarElement, PointElement } from 'chart.js'
import ChartDataLabels from 'chartjs-plugin-datalabels'

/*
 * Los números encima de la gráfica, sin pasar el ratón.
 *
 * Un gráfico de torta cuyos valores solo aparecen al señalar cada porción no sirve en
 * una reunión: nadie va a pasar el ratón por siete porciones mientras habla, y la
 * lectura acaba siendo «esa azul es la grande». Con las etiquetas dibujadas, la gráfica
 * se lee de un vistazo y se puede imprimir o proyectar.
 *
 * Se registra en el arreglo que Filament ya mira al montar cada gráfica, para no pisar
 * los complementos que registren otros.
 */
window.filamentChartJsPlugins ??= []

/*
 * Los números de las gráficas, como en el resto de la plataforma: «22.615.200» y no
 * «22615200». Vale para las cifras dibujadas que no traen su propio formato y, con el
 * idioma puesto antes de dibujar, para los ejes y el recuadro que sale al señalar.
 */
const porDefecto = ChartDataLabels.defaults.formatter

ChartDataLabels.defaults.formatter = (valor, contexto) =>
    typeof valor === 'number'
        ? valor.toLocaleString('es-CO', { maximumFractionDigits: 1 })
        : porDefecto(valor, contexto)

window.filamentChartJsPlugins.push(ChartDataLabels)
window.filamentChartJsPlugins.push({
    id: 'frondaIdioma',
    beforeInit(chart) {
        chart.config.options.locale ??= 'es-CO'
    },
})

/*
 * El complemento trae su propia copia de Chart.js y Filament dibuja con otra, así que
 * `elemento instanceof ArcElement` (o BarElement, o PointElement) daba falso:
 *  - en las tortas buscaba un eje que no tienen y la gráfica entera se caía;
 *  - en las barras caía en su ubicación de respaldo y pintaba la cifra abajo, junto a la
 *    base, en vez de encima de la barra (2026-11-19).
 * Se compara por el `id` de la clase, que es el mismo en las dos copias.
 */
for (const Element of [ArcElement, BarElement, PointElement]) {
    Object.defineProperty(Element, Symbol.hasInstance, {
        value: (element) => element?.constructor?.id === Element.id,
    })
}

/*
 * Tocar una barra o una porción de una gráfica que tiene ficha (la envuelve un elemento
 * con `data-detalle`) avisa cuál fue, con el evento `fronda-barra`; la vista abre la
 * ficha. Sobre esas gráficas el puntero es una mano (2026-11-19).
 */
window.filamentChartJsPlugins.push({
    id: 'frondaDetalle',
    afterEvent(chart, args) {
        const evento = args.event

        if (!['click', 'mousemove'].includes(evento.type) || !chart.canvas.closest('[data-detalle]')) {
            return
        }

        const puntos = chart.getElementsAtEventForMode(evento, 'nearest', { intersect: true }, false)

        if (evento.type === 'mousemove') {
            chart.canvas.style.cursor = puntos.length ? 'pointer' : 'default'

            return
        }

        if (puntos.length) {
            chart.canvas.dispatchEvent(new CustomEvent('fronda-barra', { bubbles: true, detail: puntos[0].index }))
        }
    },
})

/*
 * El color de las cifras según el tema: casi negro en claro, casi blanco en oscuro. Un
 * gris fijo se perdía sobre el fondo oscuro. Las gráficas lo usan con
 * `color: window.frondaChartLabelColor`.
 */
window.frondaChartLabelColor = () =>
    document.documentElement.classList.contains('dark') ? '#f1f5f9' : '#0f172a'
