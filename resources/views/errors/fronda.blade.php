{{--
    Las páginas de error, en español y con salida. Las de Laravel decían «403 | Forbidden» en
    una pantalla en blanco: quien abría un enlace sin permiso no tenía cómo regresar.

    Sin consultas ni sesión: la de 500 tiene que pintarse aunque la base de datos no esté.

    Recibe $codigo, $titulo y $texto. El mensaje propio del sistema («Esta OT no puede
    editarse en su estado actual.») reemplaza al texto; los que pone Laravel van en inglés o
    nombran clases internas, y esos no se muestran.
--}}
@php
    $propio = isset($exception) ? $exception->getMessage() : '';
    $texto = preg_match('/^(Esta|Este|El|La|No se|No tiene) /u', $propio) === 1 ? $propio : $texto;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $titulo }} · Fronda</title>
    <link rel="icon" href="{{ branding_asset('images/isotipo.png') }}">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1.5rem; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #f8fafc; color: #0f172a; }
        main { width: 100%; max-width: 30rem; text-align: center; }
        img { height: 4rem; margin: 0 auto 1.5rem; display: block; }
        h1 { margin: 0 0 .5rem; font-size: 1.5rem; line-height: 1.25; }
        p { margin: 0; color: #475569; line-height: 1.6; }
        .acciones { display: flex; flex-wrap: wrap; justify-content: center; gap: .75rem; margin-top: 1.75rem; }
        .acciones > * { font: inherit; font-size: .9375rem; font-weight: 600; padding: .625rem 1.125rem; border-radius: .5rem; border: 1px solid #cbd5e1; background: #fff; color: #334155; text-decoration: none; cursor: pointer; }
        .acciones .principal { background: #1a7e42; border-color: #1a7e42; color: #fff; }
        .acciones > *:focus-visible { outline: 2px solid #1a7e42; outline-offset: 2px; }
        small { display: block; margin-top: 2rem; color: #64748b; }
        @media (prefers-color-scheme: dark) {
            body { background: #0f172a; color: #f1f5f9; }
            p { color: #cbd5e1; }
            small { color: #94a3b8; }
            .acciones > :not(.principal) { background: #1e293b; border-color: #475569; color: #e2e8f0; }
        }
    </style>
</head>
<body>
    <main>
        <img src="{{ branding_asset('images/isotipo.png') }}" alt="Fronda">
        <h1>{{ $titulo }}</h1>
        <p>{{ $texto }}</p>
        <div class="acciones">
            {{-- Abierta en una pestaña nueva no hay a dónde volver: solo queda el inicio. --}}
            <button type="button" id="volver" class="principal" onclick="history.back()">← Volver</button>
            <a href="{{ url('/admin') }}">Ir al inicio</a>
        </div>
        <small>Error {{ $codigo }}</small>
    </main>
    <script>
        if (history.length < 2) {
            document.getElementById('volver').remove();
        }
    </script>
</body>
</html>
