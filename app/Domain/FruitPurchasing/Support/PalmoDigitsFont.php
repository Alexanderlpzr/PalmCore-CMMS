<?php

namespace App\Domain\FruitPurchasing\Support;

/**
 * Los números de Palmo con otra letra. Atkinson Hyperlegible raya el cero
 * (0 → Ø) y no trae otro; en precios y pesos eso confunde. Esta familia toma
 * solo los dígitos de Figtree con unicode-range, y se pone primero en la pila
 * de letras: los números salen de Figtree y todo lo demás de Atkinson.
 *
 * Figtree la descarga y la autohospeda el plugin de letras de Vite
 * (vite.config.js); aquí se leen sus archivos del manifiesto que deja la
 * compilación. Sin manifiesto (sin compilar, o con el servidor de Vite) no
 * sale nada y los números quedan en Atkinson.
 */
final class PalmoDigitsFont
{
    public const FAMILY = 'Palmo Cifras';

    /** Alias de Figtree en el manifiesto de letras. */
    public const SOURCE_ALIAS = 'figtree';

    /** Del 0 al 9 y nada más. */
    public const DIGITS = 'U+0030-0039';

    /**
     * Reglas @font-face de «Palmo Cifras», una por peso de Figtree.
     */
    public static function fontFaces(?string $manifestPath = null): string
    {
        $manifestPath ??= public_path('build/fonts-manifest.json');

        if (! is_file($manifestPath)) {
            return '';
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $variants = $manifest['families'][self::SOURCE_ALIAS]['variants'] ?? [];
        $faces = [];

        foreach ($variants as $key => $variant) {
            [$weight, $style] = array_pad(explode(':', (string) $key, 2), 2, 'normal');
            $file = self::latinWoff2($variant['files'] ?? []);

            if ($file === null || ! ctype_digit($weight) || ! in_array($style, ['normal', 'italic'], true)) {
                continue;
            }

            $faces[] = sprintf(
                "@font-face { font-family: '%s'; font-style: %s; font-weight: %s; font-display: swap; src: url('/build/%s') format('woff2'); unicode-range: %s; }",
                self::FAMILY,
                $style,
                $weight,
                $file,
                self::DIGITS,
            );
        }

        return implode("\n", $faces);
    }

    /**
     * El archivo woff2 del juego latino básico, que es el que trae los dígitos.
     *
     * @param  list<array{file?: string, format?: string, unicodeRange?: string}>  $files
     */
    private static function latinWoff2(array $files): ?string
    {
        foreach ($files as $file) {
            $path = $file['file'] ?? '';

            if (($file['format'] ?? null) === 'woff2'
                && str_starts_with($file['unicodeRange'] ?? '', 'U+0000-00FF')
                && preg_match('/^[\w\/.-]+\.woff2$/', $path) === 1) {
                return $path;
            }
        }

        return null;
    }
}
