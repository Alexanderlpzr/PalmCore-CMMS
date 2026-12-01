<?php

namespace App\Domain\Commercial\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Guarda los topes en `settings.commercial` de la empresa y los lee una vez por petición. */
class CommercialSettingsStore
{
    /** @var array<string, CommercialSettings> */
    private array $loaded = [];

    public function get(?string $tenantId): CommercialSettings
    {
        if ($tenantId === null) {
            return new CommercialSettings;
        }

        return $this->loaded[$tenantId] ??= CommercialSettings::fromArray(
            (array) data_get(Tenant::query()->find($tenantId)?->settings, 'commercial.limits', []),
        );
    }

    public function save(Tenant $tenant, CommercialSettings $settings, User $user): void
    {
        if ($settings->nationalRedAtMost >= $settings->nationalGreenFrom) {
            throw new \DomainException('El verde del semáforo debe empezar por encima del rojo.');
        }

        DB::transaction(function () use ($tenant, $settings, $user): void {
            // Con candado: los ajustes de las demás áreas viven en el mismo campo.
            $fresh = Tenant::query()->lockForUpdate()->findOrFail($tenant->getKey());
            $all = $fresh->settings ?? [];
            data_set($all, 'commercial.limits', $settings->toArray());
            data_set($all, 'commercial.updated_by', $user->name);
            data_set($all, 'commercial.updated_at', now()->toIso8601String());
            $fresh->forceFill(['settings' => $all])->save();
            $tenant->setRawAttributes($fresh->getAttributes(), true);
        });

        unset($this->loaded[$tenant->getKey()]);
    }
}
