<?php

namespace App\Support;

/** Tamaños y tiempos de máquina como se leen: «12,2 GB», «340 MB», «3 min 20 s». */
final class ServerUnits
{
    public static function bytes(int|float|null $bytes): string
    {
        if ($bytes === null) {
            return '—';
        }

        foreach (['GB' => 1024 ** 3, 'MB' => 1024 ** 2, 'KB' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                $amount = $bytes / $size;

                return number_format($amount, $amount < 10 && $unit !== 'KB' ? 1 : 0, ',', '.').' '.$unit;
            }
        }

        return ((int) $bytes).' B';
    }

    public static function seconds(int|float|null $seconds): string
    {
        $seconds = (float) $seconds;

        return match (true) {
            $seconds <= 0 => '0 s',
            $seconds < 1 => 'menos de 1 s',
            round($seconds) < 60 => ((int) round($seconds)).' s',
            $seconds < 3600 => trim(intdiv((int) round($seconds), 60).' min '.(($rest = (int) round($seconds) % 60) > 0 ? "{$rest} s" : '')),
            default => Hours::format($seconds / 3600),
        };
    }
}
