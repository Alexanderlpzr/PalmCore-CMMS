{{--
    El menú abre solo el grupo de la pantalla donde se está (2026-12-12). El del
    superadministrador tiene 66 opciones y ocupaba más de cinco pantallas de alto.

    Quien tiene pocas opciones —almacén, SST— lo ve todo abierto: plegarlo solo agregaría un
    clic. Va después de los grupos y antes de que arranque Alpine, que lee de aquí cuáles están
    plegados; por eso el menú no parpadea. Plegar o abrir a mano sigue funcionando.
--}}
<script>
    (() => {
        if (window.Alpine?.store('sidebar')) {
            return
        }

        const CABEN_ABIERTAS = 12
        const CLAVE = 'filament:sidebar:collapsed_groups'
        const menu = document.currentScript.closest('nav')
        const grupos = [...menu.querySelectorAll('.fi-sidebar-group.fi-collapsible')].filter((grupo) => grupo.dataset.groupLabel)
        const nombres = grupos.map((grupo) => grupo.dataset.groupLabel)
        const enUso = grupos.find((grupo) => grupo.classList.contains('fi-active'))?.dataset.groupLabel
        let abiertos = nombres

        if (menu.querySelectorAll('.fi-sidebar-item').length > CABEN_ABIERTAS) {
            abiertos = [enUso]

            // Una pantalla que no está en ningún grupo deja abierto el que estaba.
            if (! enUso) {
                const plegados = JSON.parse(localStorage.getItem(CLAVE)) ?? []

                abiertos = nombres.filter((nombre) => ! plegados.includes(nombre))
                abiertos = abiertos.length === 1 ? abiertos : []
            }
        }

        localStorage.setItem(CLAVE, JSON.stringify(nombres.filter((nombre) => ! abiertos.includes(nombre))))

        grupos.forEach((grupo) => {
            const abierto = abiertos.includes(grupo.dataset.groupLabel)

            grupo.classList.toggle('fi-collapsed', ! abierto)
            grupo.querySelector('.fi-sidebar-group-items').style.display = abierto ? '' : 'none'
        })
    })()
</script>
