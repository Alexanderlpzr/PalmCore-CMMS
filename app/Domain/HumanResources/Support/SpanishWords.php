<?php

namespace App\Domain\HumanResources\Support;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Números y fechas en letras, como los escriben los formatos de talento humano: «seis (06)
 * de octubre del año dos mil veintiséis (2026)» y «Un millón setecientos cincuenta mil
 * novecientos cinco» pesos.
 *
 * Las palabras están aquí y no se le piden a intl: el servidor solo trae los datos de inglés
 * y, sin avisar, los certificados salían con «two thousand twenty-six».
 */
final class SpanishWords
{
    private const UP_TO_TWENTY_NINE = [
        'cero', 'uno', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve',
        'diez', 'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve',
        'veinte', 'veintiuno', 'veintidós', 'veintitrés', 'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete', 'veintiocho', 'veintinueve',
    ];

    private const TENS = [3 => 'treinta', 'cuarenta', 'cincuenta', 'sesenta', 'setenta', 'ochenta', 'noventa'];

    private const HUNDREDS = [1 => 'ciento', 'doscientos', 'trescientos', 'cuatrocientos', 'quinientos', 'seiscientos', 'setecientos', 'ochocientos', 'novecientos'];

    /** El número en letras: 21 → «veintiuno». */
    public static function number(int $number): string
    {
        return self::spell($number);
    }

    /**
     * El valor en pesos en letras, para ir delante de «pesos m/cte.»: «veintiún» y no
     * «veintiuno» pesos. El millón redondo lleva «de»: «un millón de» pesos.
     */
    public static function amount(float $amount): string
    {
        $words = self::shorten(self::spell((int) round($amount)));

        return preg_match('/(millón|millones)$/u', $words) ? $words.' de' : $words;
    }

    /** La cifra con puntos de mil: 1750905 → «1.750.905». */
    public static function figure(float $amount): string
    {
        return number_format((int) round($amount), 0, ',', '.');
    }

    /** «seis (06) de octubre del año dos mil veintiséis (2026)»; sin ceros, «dos (2) de marzo…». */
    public static function date(CarbonInterface $date, bool $padded = true): string
    {
        return self::day($date, $padded).' de '.self::month($date).' del año '.self::number($date->year).' ('.$date->year.')';
    }

    /** «los treinta (30) días del mes de octubre de dos mil veintiséis (2026)». */
    public static function daysOfMonth(CarbonInterface $date, bool $padded = true): string
    {
        return 'los '.self::day($date, $padded).' días del mes de '.self::month($date).' de '.self::number($date->year).' ('.$date->year.')';
    }

    /** «seis (06)», o «seis (6)» sin el cero. */
    public static function day(CarbonInterface $date, bool $padded = true): string
    {
        return self::dayWords($date).' ('.($padded ? $date->format('d') : $date->day).')';
    }

    /** El día en letras; el 1 es «primero». */
    public static function dayWords(CarbonInterface $date): string
    {
        return $date->day === 1 ? 'primero' : self::number($date->day);
    }

    public static function month(CarbonInterface $date): string
    {
        return mb_strtolower($date->locale('es')->translatedFormat('F'));
    }

    /** La primera letra en mayúscula, sin tocar el resto. */
    public static function capitalize(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    private static function spell(int $number): string
    {
        if ($number < 0 || $number >= 1_000_000_000_000) {
            throw new InvalidArgumentException("No se escribe en letras el número {$number}.");
        }

        $millions = intdiv($number, 1_000_000);
        $thousands = intdiv($number % 1_000_000, 1_000);
        $rest = $number % 1_000;

        $words = array_filter([
            match (true) {
                $millions === 0 => null,
                $millions === 1 => 'un millón',
                default => self::shorten(self::spell($millions)).' millones',
            },
            match (true) {
                $thousands === 0 => null,
                $thousands === 1 => 'mil',
                default => self::shorten(self::belowThousand($thousands)).' mil',
            },
            $rest > 0 || $number === 0 ? self::belowThousand($rest) : null,
        ]);

        return implode(' ', $words);
    }

    private static function belowThousand(int $number): string
    {
        if ($number === 100) {
            return 'cien';
        }

        if ($number > 100) {
            $rest = $number % 100;

            return self::HUNDREDS[intdiv($number, 100)].($rest > 0 ? ' '.self::belowThousand($rest) : '');
        }

        if ($number < 30) {
            return self::UP_TO_TWENTY_NINE[$number];
        }

        $unit = $number % 10;

        return self::TENS[intdiv($number, 10)].($unit > 0 ? ' y '.self::UP_TO_TWENTY_NINE[$unit] : '');
    }

    /** Delante de un sustantivo el uno se acorta: «veintiún mil», «treinta y un millones». */
    private static function shorten(string $words): string
    {
        return (string) preg_replace(['/veintiuno$/u', '/\buno$/u'], ['veintiún', 'un'], $words);
    }
}
