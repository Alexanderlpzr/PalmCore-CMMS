<?php

use App\Domain\Commercial\Support\SplitLoad;
use Illuminate\Database\Migrations\Migration;

/**
 * Los camiones cuya llegada se partió en varias facturas guardaban en cada parte el peso
 * de salida del camión entero (pedido 2026-12-03): se reparte según lo que llegó en cada
 * una. Idempotente: ya repartidas, las partes dejan de tener la misma salida.
 */
return new class extends Migration
{
    public function up(): void
    {
        SplitLoad::rebalanceStored();
    }

    public function down(): void
    {
        // Lo repartido no se vuelve a duplicar.
    }
};
