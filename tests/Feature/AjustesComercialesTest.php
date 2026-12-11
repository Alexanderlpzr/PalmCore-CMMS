<?php

use App\Domain\Commercial\Enums\DispatchStatus;
use App\Domain\Commercial\Enums\Market;
use App\Domain\Commercial\Services\CommercialNotices;
use App\Domain\Commercial\Support\CommercialSettings;
use App\Domain\Commercial\Support\CommercialSettingsStore;
use App\Filament\Pages\AjustesComerciales;
use App\Filament\Resources\Commercial\Customer\Pages\ManageCustomers;
use App\Filament\Resources\Commercial\KernelInventoryCount\Pages\ManageKernelInventoryCounts;
use App\Filament\Resources\Commercial\SalesDispatch\Pages\ListSalesDispatches;
use App\Filament\Resources\Commercial\SalesDispatch\Pages\ViewSalesDispatch;
use App\Filament\Resources\Commercial\SalesOffer\Pages\ListSalesOffers;
use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\Customer;
use App\Models\KernelInventoryCount;
use App\Models\SalesDispatch;
use App\Models\SalesOffer;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * Los topes del módulo comercial los cambia la Directora, y lo que borra lo puede recuperar.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00'));

    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Bogota']);
    app(TenantRolesSeeder::class)->run($this->tenant);
    setPermissionsTeamId($this->tenant->id);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    CurrentTenant::set($this->tenant);

    $this->entra = function (string $rol): User {
        $user = User::factory()->create(['is_active' => true, 'name' => "Cuenta {$rol}"]);
        $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $user->assignRole($rol);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->tenant);

        return $user;
    };
});

it('starts with the values the module was built with', function (): void {
    ($this->entra)('direccion-administrativa');

    expect(CommercialSettings::current()->toArray())->toBe((new CommercialSettings)->toArray());

    Livewire::test(AjustesComerciales::class)
        ->assertOk()
        ->assertSchemaStateSet(['nationalRedAtMost' => 50, 'paymentTermsDays' => 30, 'lastTruckTons' => 34]);
});

it('applies the new limits everywhere and keeps the other settings', function (): void {
    $this->tenant->forceFill(['settings' => ['inventory' => ['warehouse_dispatch' => true]]])->save();
    $directora = ($this->entra)('direccion-administrativa');
    $cliente = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'payment_terms_days' => 30]);
    $oferta = SalesOffer::factory()->create(['tenant_id' => $this->tenant->id, 'customer_id' => $cliente->id, 'contracted_tons' => 10]);
    $despacho = SalesDispatch::factory()->invoiced()->create(['customer_id' => $cliente->id, 'invoiced_on' => '2026-11-01', 'arrival_acidity' => 4]);

    expect($despacho->hasHighAcidity())->toBeFalse()
        ->and($oferta->isClosed())->toBeFalse()
        ->and(Market::nationalShareTone(0.55))->toBe('warning');

    Livewire::test(AjustesComerciales::class)
        ->fillForm(['nationalRedAtMost' => 60, 'nationalGreenFrom' => 80, 'acidityLimit' => 3.5, 'paymentTermsDays' => 20, 'closingToleranceTons' => 12])
        ->call('guardar')
        ->assertHasNoFormErrors();

    expect($despacho->hasHighAcidity())->toBeTrue()
        ->and($oferta->isClosed())->toBeTrue()
        ->and(SalesOffer::query()->open()->count())->toBe(0)
        ->and(Market::nationalShareTone(0.55))->toBe('danger')
        ->and($cliente->refresh()->payment_terms_days)->toBe(30)
        ->and($this->tenant->refresh()->dispatchesPartsFromWarehouse())->toBeTrue()
        ->and(data_get($this->tenant->settings, 'commercial.updated_by'))->toBe($directora->name);
});

it('uses the limits of each company in the daily notices', function (): void {
    Notification::fake();
    $directora = ($this->entra)('direccion-administrativa');
    $cliente = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'payment_terms_days' => 30]);
    SalesDispatch::factory()->invoiced()->create(['customer_id' => $cliente->id, 'invoiced_on' => '2026-10-10']);
    SalesDispatch::factory()->unloaded()->create(['customer_id' => $cliente->id, 'unloaded_on' => '2026-11-25']);

    app(CommercialSettingsStore::class)->save($this->tenant, CommercialSettings::fromArray(['uninvoicedAfterDays' => 15]), $directora);

    expect(app(CommercialNotices::class)->send())->toMatchArray(['overdue' => 1, 'uninvoiced' => 0]);
});

it('proposes the payment terms to a new customer', function (): void {
    $directora = ($this->entra)('direccion-administrativa');
    app(CommercialSettingsStore::class)->save($this->tenant, CommercialSettings::fromArray(['paymentTermsDays' => 45]), $directora);

    Livewire::test(ManageCustomers::class)
        ->mountAction('create')
        ->assertSchemaStateSet(['payment_terms_days' => 45]);
});

it('rejects a green that does not start above the red', function (): void {
    ($this->entra)('direccion-administrativa');

    Livewire::test(AjustesComerciales::class)
        ->fillForm(['nationalRedAtMost' => 70, 'nationalGreenFrom' => 60])
        ->call('guardar')
        ->assertHasFormErrors(['nationalGreenFrom']);

    expect(CommercialSettings::current()->nationalRedAtMost)->toBe(50.0);
});

it('is only for the director', function (string $rol): void {
    ($this->entra)($rol);

    expect(AjustesComerciales::canAccess())->toBeFalse();
})->with(['auxiliar-direccion-administrativa', 'administrador-general', 'gerencia-general', 'produccion']);

it('recovers a deleted dispatch, and does not touch it meanwhile', function (): void {
    ($this->entra)('direccion-administrativa');
    $cliente = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $despacho = SalesDispatch::factory()->unloaded()->create(['customer_id' => $cliente->id]);

    Livewire::test(ListSalesDispatches::class)->callAction(TestAction::make('delete')->table($despacho));
    expect($despacho->refresh()->trashed())->toBeTrue();

    Livewire::test(ViewSalesDispatch::class, ['record' => $despacho->getRouteKey()])
        ->assertActionHidden('registrarFactura')
        ->assertActionHidden('edit')
        ->assertActionVisible('restore');

    Livewire::test(ListSalesDispatches::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('restore')->table($despacho));

    expect($despacho->refresh()->trashed())->toBeFalse()
        ->and($despacho->status)->toBe(DispatchStatus::Descargado);
});

it('recovers a deleted offer and a deleted inventory count', function (): void {
    ($this->entra)('direccion-administrativa');
    $cliente = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $oferta = SalesOffer::factory()->create(['tenant_id' => $this->tenant->id, 'customer_id' => $cliente->id]);
    $corte = KernelInventoryCount::factory()->create(['tenant_id' => $this->tenant->id]);
    $oferta->delete();
    $corte->delete();

    Livewire::test(ListSalesOffers::class)->filterTable('trashed', false)->callAction(TestAction::make('restore')->table($oferta));
    Livewire::test(ManageKernelInventoryCounts::class)->filterTable('trashed', false)->callAction(TestAction::make('restore')->table($corte));

    expect($oferta->refresh()->trashed())->toBeFalse()
        ->and($corte->refresh()->trashed())->toBeFalse();
});

it('says where the deleted count is instead of failing', function (): void {
    ($this->entra)('direccion-administrativa');
    $corte = KernelInventoryCount::factory()->create(['tenant_id' => $this->tenant->id, 'counted_on' => '2026-11-20']);
    $corte->delete();

    Livewire::test(ManageKernelInventoryCounts::class)
        ->callAction('create', data: ['counted_on' => '2026-11-20', 'pko_tons' => 5])
        ->assertHasActionErrors(['counted_on']);
});

it('does not show the trash to the assistant', function (): void {
    ($this->entra)('auxiliar-direccion-administrativa');
    $cliente = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $despacho = SalesDispatch::factory()->invoiced()->create(['customer_id' => $cliente->id]);

    Livewire::test(ListSalesDispatches::class)
        ->assertActionHidden(TestAction::make('delete')->table($despacho))
        ->assertActionHidden(TestAction::make('restore')->table($despacho));
});

it('shows the pesos the Colombian way and on one line', function (): void {
    // Pedido 2026-12-10: «COP 136,908,650» se partía en dos renglones en la ficha.
    ($this->entra)('direccion-administrativa');
    $cliente = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $despacho = SalesDispatch::factory()->invoiced(139_646_823)->create(['customer_id' => $cliente->id]);

    Livewire::test(ViewSalesDispatch::class, ['record' => $despacho->getRouteKey()])
        ->assertSee("$\u{a0}139.646.823")
        ->assertDontSee('COP 139,646,823')
        ->assertSeeHtml('whitespace-nowrap');
});
