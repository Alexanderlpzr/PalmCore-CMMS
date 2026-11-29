<?php

use App\Domain\FruitPurchasing\Support\PalmoDigitsFont;

/*
 * Atkinson Hyperlegible raya el cero; los números de Palmo salen de Figtree,
 * limitada a los dígitos con unicode-range.
 */

/**
 * Manifiesto de letras como el que deja `npm run build`, en un archivo temporal.
 *
 * @param  array<string, mixed>  $families
 */
function fontsManifestFile(array $families): string
{
    $path = tempnam(sys_get_temp_dir(), 'fonts-manifest');
    file_put_contents($path, json_encode(['version' => 1, 'families' => $families]));

    return $path;
}

it('toma de Figtree solo los dígitos, con el woff2 del juego latino de cada peso', function (): void {
    $latin = 'U+0000-00FF,U+0131,U+0152-0153';
    $path = fontsManifestFile([
        'figtree' => ['variants' => [
            '400:normal' => ['files' => [
                ['file' => 'assets/figtree-400-normal-a.woff2', 'format' => 'woff2', 'unicodeRange' => $latin],
                ['file' => 'assets/figtree-400-normal-a.woff', 'format' => 'woff', 'unicodeRange' => $latin],
                ['file' => 'assets/figtree-400-normal-ext.woff2', 'format' => 'woff2', 'unicodeRange' => 'U+0100-02BA'],
            ]],
            '800:normal' => ['files' => [
                ['file' => 'assets/figtree-800-normal-b.woff2', 'format' => 'woff2', 'unicodeRange' => $latin],
            ]],
        ]],
    ]);

    $css = PalmoDigitsFont::fontFaces($path);

    expect($css)
        ->toContain("font-family: 'Palmo Cifras'; font-style: normal; font-weight: 400;")
        ->toContain("src: url('/build/assets/figtree-400-normal-a.woff2') format('woff2'); unicode-range: U+0030-0039;")
        ->toContain("font-weight: 800; font-display: swap; src: url('/build/assets/figtree-800-normal-b.woff2')")
        ->not->toContain('figtree-400-normal-ext')
        ->not->toContain('.woff\'')
        ->and(substr_count($css, '@font-face'))->toBe(2);

    unlink($path);
});

it('no saca nada sin manifiesto o sin Figtree: los números quedan en Atkinson', function (): void {
    expect(PalmoDigitsFont::fontFaces(sys_get_temp_dir().'/no-existe-fonts-manifest.json'))->toBe('');

    $path = fontsManifestFile(['instrument-sans' => ['variants' => []]]);
    expect(PalmoDigitsFont::fontFaces($path))->toBe('');
    unlink($path);
});

it('no escribe en el CSS rutas raras que vengan en el manifiesto', function (): void {
    $path = fontsManifestFile([
        'figtree' => ['variants' => [
            '400:normal' => ['files' => [
                ['file' => "assets/x.woff2'); } body { color: red", 'format' => 'woff2', 'unicodeRange' => 'U+0000-00FF'],
            ]],
        ]],
    ]);

    expect(PalmoDigitsFont::fontFaces($path))->toBe('');
    unlink($path);
});
