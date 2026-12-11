<?php

use App\Models\OilTank;
use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;

/**
 * El Pajuil estrena un segundo tanque de aceite (pedido del 2026-12-11): «Tanque 2», a
 * continuación del 1. La capacidad queda en blanco como la del 1; la Directora la llena
 * en Producción → Tanques. Una sola vez: si ya existe, no se toca.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tenant = Tenant::query()->where('slug', 'ELPAJUIL')->first();

        if (! $tenant) {
            return;
        }

        $exists = OilTank::query()->withoutGlobalScopes()->withTrashed()
            ->where('tenant_id', $tenant->getKey())
            ->where('name', 'Tanque 2')
            ->exists();

        if ($exists) {
            return;
        }

        $nextOrder = (int) OilTank::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenant->getKey())
            ->max('sort_order') + 1;

        OilTank::query()->withoutGlobalScopes()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Tanque 2',
            'sort_order' => $nextOrder,
            'is_active' => true,
        ]);
    }

    public function down(): void
    {
        // Queda: ya es un tanque de la empresa, con sus mediciones.
    }
};
