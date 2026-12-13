<?php

namespace App\Domain\Platform\Enums;

use Carbon\CarbonImmutable;

/** El período que se mira en la página del servidor, siempre en días de Colombia. */
enum UsagePeriod: string
{
    public const TIMEZONE = 'America/Bogota';

    case Today = 'hoy';
    case Week = '7';
    case Month = '30';
    case Quarter = '90';

    public function label(): string
    {
        return match ($this) {
            self::Today => 'Hoy',
            self::Week => '7 días',
            self::Month => '30 días',
            self::Quarter => '90 días',
        };
    }

    /** El primer día del período, hoy incluido. */
    public function start(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay()->subDays(match ($this) {
            self::Today => 0,
            self::Week => 6,
            self::Month => 29,
            self::Quarter => 89,
        });
    }

    /** Cada cuánto va un punto de la gráfica: cada medición, cada hora o cada día. */
    public function bucket(): string
    {
        return match ($this) {
            self::Today => 'minute',
            self::Week => 'hour',
            self::Month, self::Quarter => 'day',
        };
    }

    public function labelFormat(): string
    {
        return match ($this) {
            self::Today => 'H:i',
            self::Week => 'D j, H:i',
            self::Month, self::Quarter => 'j M',
        };
    }
}
