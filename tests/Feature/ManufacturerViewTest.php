<?php

use App\Filament\Resources\Manufacturers\ManufacturerResource;
use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\Manufacturer;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/* La ficha del fabricante daba error 500 siempre: su sitio web no decía a dónde enlazar. */

it('opens a manufacturer with and without a website', function (?string $website): void {
    $tenant = Tenant::factory()->create();
    CurrentTenant::set($tenant);
    $admin = User::factory()->create(['is_active' => true, 'is_super_admin' => true]);
    $admin->tenants()->attach($tenant->id, ['joined_at' => now()]);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($tenant);

    $manufacturer = Manufacturer::factory()->create(['tenant_id' => $tenant->id, 'website' => $website]);

    $page = Livewire::test(ManufacturerResource::getPages()['view']->getPage(), ['record' => $manufacturer->getKey()])
        ->assertOk()
        ->assertSee($manufacturer->name);

    if ($website !== null) {
        $page->assertSee('href="'.$website.'"', escape: false);
    }
})->with(['con sitio web' => 'https://fabricante.example', 'sin sitio web' => null]);
