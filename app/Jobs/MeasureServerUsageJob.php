<?php

namespace App\Jobs;

use App\Domain\Platform\Services\ServerMeasurementService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Mide el servidor cada quince minutos, para la página «Servidor» de la plataforma. */
class MeasureServerUsageJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Una medición perdida no se repite: la siguiente cubre el intervalo entero. */
    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(ServerMeasurementService $measurement): void
    {
        $measurement->measure();
    }
}
