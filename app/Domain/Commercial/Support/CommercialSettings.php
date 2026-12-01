<?php

namespace App\Domain\Commercial\Support;

use App\Infrastructure\Tenancy\CurrentTenant;

/**
 * Los topes del módulo comercial. Nacen con lo que pidió la Directora Administrativa al
 * montarlo y ella los cambia en «Ajustes comerciales».
 */
final readonly class CommercialSettings
{
    public function __construct(
        /** Parte nacional de las ventas (%): con esto o menos, rojo. */
        public float $nationalRedAtMost = 50.0,
        /** Desde esta parte nacional (%), verde; entre las dos, ámbar. */
        public float $nationalGreenFrom = 70.0,
        /** Acidez (%) por encima de la cual se marca y se avisa. */
        public float $acidityLimit = 5.0,
        /** Plazo de pago con el que nace un cliente nuevo. */
        public int $paymentTermsDays = 30,
        /** Días desde que el cliente recibió para avisar que falta la factura. */
        public int $uninvoicedAfterDays = 3,
        /** Una medición de tanques de más días que esto ya no sirve. */
        public int $staleTankAfterDays = 2,
        /** Una tractomula: a una oferta con este saldo o menos le queda un cargue. */
        public float $lastTruckTons = 34.0,
        /** Lo que puede quedar sin despachar y aun así darse la oferta por cumplida (tn). */
        public float $closingToleranceTons = 1.0,
    ) {}

    /** Los de una empresa; sin empresa, los de fábrica. */
    public static function for(?string $tenantId): self
    {
        return app(CommercialSettingsStore::class)->get($tenantId);
    }

    /** Los de la empresa abierta. */
    public static function current(): self
    {
        $tenant = filament()->getTenant() ?? CurrentTenant::get();

        return self::for($tenant?->getKey());
    }

    /** @param  array<string, mixed>  $values */
    public static function fromArray(array $values): self
    {
        $defaults = new self;

        return new self(
            nationalRedAtMost: (float) ($values['nationalRedAtMost'] ?? $defaults->nationalRedAtMost),
            nationalGreenFrom: (float) ($values['nationalGreenFrom'] ?? $defaults->nationalGreenFrom),
            acidityLimit: (float) ($values['acidityLimit'] ?? $defaults->acidityLimit),
            paymentTermsDays: (int) ($values['paymentTermsDays'] ?? $defaults->paymentTermsDays),
            uninvoicedAfterDays: (int) ($values['uninvoicedAfterDays'] ?? $defaults->uninvoicedAfterDays),
            staleTankAfterDays: (int) ($values['staleTankAfterDays'] ?? $defaults->staleTankAfterDays),
            lastTruckTons: (float) ($values['lastTruckTons'] ?? $defaults->lastTruckTons),
            closingToleranceTons: (float) ($values['closingToleranceTons'] ?? $defaults->closingToleranceTons),
        );
    }

    /** «50 %» o «52,5 %», para decir el tope donde se usa. */
    public function percent(string $field): string
    {
        return rtrim(rtrim(number_format((float) $this->{$field}, 1, ',', ''), '0'), ',').' %';
    }

    /** @return array<string, float|int> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
