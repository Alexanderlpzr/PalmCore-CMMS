<?php

use App\Filament\Resources\Maintenance\WorkOrder\Pages\ListWorkOrders;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * En el celular las listas muestran dos filtros y el resto se abre con «Más filtros»
 * (2026-12-13). La hoja de estilos esconde los demás solo si el botón está en la tabla: sin
 * él, no habría forma de abrirlos.
 */

it('trae el botón de los demás filtros en la barra de la tabla', function (): void {
    $this->actingAs(User::factory()->create(['is_super_admin' => true, 'is_active' => true]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant(Tenant::factory()->create());

    Livewire::test(ListWorkOrders::class)
        ->assertSeeHtml('class="fronda-mas-filtros"')
        ->assertSee('Más filtros');
});
