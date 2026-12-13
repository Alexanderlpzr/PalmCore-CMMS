<?php

use App\Domain\Commercial\Enums\CommercialProduct;
use App\Domain\Commercial\Enums\DispatchStatus;
use App\Domain\Commercial\Enums\Market;
use App\Domain\Commercial\Services\DispatchWorkbookImporter;
use App\Domain\Commercial\Support\SplitLoad;
use App\Filament\Pages\CuadroCruce;
use App\Filament\Pages\Inicio;
use App\Filament\Resources\Commercial\Customer\CustomerResource;
use App\Filament\Resources\Commercial\SalesDispatch\Pages\CreateSalesDispatch;
use App\Filament\Resources\Commercial\SalesDispatch\Pages\ListSalesDispatches;
use App\Filament\Resources\Commercial\SalesDispatch\Pages\ViewSalesDispatch;
use App\Filament\Resources\Commercial\SalesDispatch\SalesDispatchResource;
use App\Filament\Resources\Commercial\SalesOffer\Pages\ListSalesOffers;
use App\Filament\Resources\Commercial\SalesOffer\SalesOfferResource;
use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Role;
use App\Models\SalesDispatch;
use App\Models\SalesOffer;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Spatie\Permission\PermissionRegistrar;

/*
 * El módulo comercial de la Directora Administrativa: el Excel «Proyección vs Despacho»
 * hecho pantalla. Un despacho por cargue que avanza solo con sus datos —descargue,
 * factura, pago— y descuenta el peso de llegada de su oferta mercantil.
 *
 * Hoy es el 17 de noviembre de 2026.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 09:00'));

    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Bogota']);
    app(TenantRolesSeeder::class)->run($this->tenant);
    setPermissionsTeamId($this->tenant->id);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    CurrentTenant::set($this->tenant);

    $persona = function (string $rol, string $nombre): User {
        $user = User::factory()->create(['is_active' => true, 'name' => $nombre]);
        $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $user->assignRole($rol);

        return $user;
    };

    $this->directora = $persona('direccion-administrativa', 'Directora Administrativa');
    $this->administrador = $persona('administrador-general', 'Administrador');
    $this->mantenimiento = $persona('mantenimiento', 'Mantenimiento');

    $this->manuelita = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Manuelita', 'market' => Market::Nacional->value]);
    $this->acepalma = Customer::factory()->export()->create(['tenant_id' => $this->tenant->id, 'name' => 'Acepalma']);
});

function enElPanel(User $user): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant(test()->tenant);
}

it('moves a load from in transit to paid with its own data, not with a status picker', function (): void {
    $despacho = SalesDispatch::factory()->create(['customer_id' => $this->manuelita->id, 'departure_weight_tons' => 34.26]);
    expect($despacho->status)->toBe(DispatchStatus::Cargado);

    enElPanel($this->directora);

    Livewire::test(ViewSalesDispatch::class, ['record' => $despacho->getRouteKey()])
        ->assertActionVisible('registrarDescargue')
        ->assertActionHidden('registrarFactura')
        ->callAction('registrarDescargue', [
            'unloaded_on' => '2026-11-17',
            'arrival_weight_tons' => 34.20,
            'arrival_acidity' => 4.86,
            'settlement_amount' => 145_000_000,
            'quality_bonus' => 80_461,
        ])
        ->assertHasNoActionErrors();

    expect($despacho->fresh()->status)->toBe(DispatchStatus::Descargado)
        ->and($despacho->fresh()->weightDifference())->toBe(0.06);

    // La factura propone lo liquidado más la bonificación.
    Livewire::test(ViewSalesDispatch::class, ['record' => $despacho->getRouteKey()])
        ->mountAction('registrarFactura')
        ->assertActionDataSet(['invoice_amount' => 145_080_461.0])
        ->setActionData(['invoice_number' => '980', 'invoiced_on' => '2026-11-17', 'invoice_amount' => 145_080_461])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($despacho->fresh()->status)->toBe(DispatchStatus::Facturado)
        ->and($despacho->fresh()->invoiceDifference())->toBe(0.0);

    Livewire::test(ViewSalesDispatch::class, ['record' => $despacho->getRouteKey()])
        ->callAction('registrarPago', ['paid_on' => '2026-11-17'])
        ->assertHasNoActionErrors();

    expect($despacho->fresh()->status)->toBe(DispatchStatus::Pagado);
});

it('computes the freight, the net price per ton and the shrinkage like the Excel', function (): void {
    $despacho = SalesDispatch::factory()->invoiced(145_149_131)->create([
        'customer_id' => $this->manuelita->id,
        'departure_weight_tons' => 34.26,
        'arrival_weight_tons' => 34.20,
        'freight_rate_per_ton' => 125_000,
    ]);

    // 125.000 × 34,20 = 4.275.000; (145.149.131 − 4.275.000) / 34,26.
    expect($despacho->freightCost())->toBe(4_275_000.0)
        ->and(round($despacho->netPricePerTon(), 2))->toBe(4_111_912.76)
        ->and(round($despacho->shrinkageRatio(), 5))->toBe(0.00175);
});

it('discounts the arrival weight from the offer and closes it within one ton', function (): void {
    $oferta = SalesOffer::factory()->create(['customer_id' => $this->acepalma->id, 'number' => '4800016484', 'contracted_tons' => 68]);

    SalesDispatch::factory()->unloaded(34.10)->create(['customer_id' => $this->acepalma->id, 'sales_offer_id' => $oferta->id]);
    // En tránsito: no cuenta hasta que llegue.
    SalesDispatch::factory()->create(['customer_id' => $this->acepalma->id, 'sales_offer_id' => $oferta->id, 'departure_weight_tons' => 34]);

    expect($oferta->fresh()->remainingTons())->toBe(33.9)
        ->and($oferta->fresh()->isClosed())->toBeFalse()
        ->and(SalesOffer::query()->open()->pluck('id')->all())->toBe([$oferta->id]);

    SalesDispatch::query()->where('status', DispatchStatus::Cargado->value)->first()->update(['arrival_weight_tons' => 33.2, 'unloaded_on' => '2026-11-17']);

    expect($oferta->fresh()->remainingTons())->toBe(0.7)
        ->and($oferta->fresh()->isClosed())->toBeTrue()
        ->and(SalesOffer::query()->closed()->pluck('id')->all())->toBe([$oferta->id]);
});

it('offers only the open offers of the customer for that product when registering a load', function (): void {
    $abierta = SalesOffer::factory()->create(['customer_id' => $this->acepalma->id, 'number' => 'A-1', 'contracted_tons' => 100]);
    $cerrada = SalesOffer::factory()->create(['customer_id' => $this->acepalma->id, 'number' => 'C-1', 'contracted_tons' => 34]);
    SalesDispatch::factory()->unloaded(34)->create(['customer_id' => $this->acepalma->id, 'sales_offer_id' => $cerrada->id]);
    SalesOffer::factory()->create(['customer_id' => $this->acepalma->id, 'number' => 'P-1', 'product' => CommercialProduct::Pko->value]);
    SalesOffer::factory()->create(['customer_id' => $this->manuelita->id, 'number' => 'M-1']);

    expect(array_keys(SalesDispatchResource::offerOptions($this->acepalma->id, 'cpo')))->toBe([$abierta->id])
        // Al editar, la que ya tiene sigue en la lista aunque esté cerrada.
        ->and(array_keys(SalesDispatchResource::offerOptions($this->acepalma->id, 'cpo', $cerrada->id)))->toEqualCanonicalizing([$abierta->id, $cerrada->id]);

    $transportadora = Carrier::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Suracarga']);
    enElPanel($this->directora);

    Livewire::test(CreateSalesDispatch::class)
        ->fillForm([
            'product' => 'cpo',
            'loaded_on' => '2026-11-17',
            'customer_id' => $this->acepalma->id,
        ])
        ->assertFormSet(['market' => 'exportacion'])
        ->fillForm([
            'sales_offer_id' => $abierta->id,
            'carrier_id' => $transportadora->id,
            'plate' => 'xic-607',
            'remission_number' => '14500',
            'departure_weight_tons' => 34.5,
            'departure_acidity' => 4.2,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $despacho = SalesDispatch::query()->where('remission_number', '14500')->sole();
    expect($despacho->plate)->toBe('XIC607')
        ->and($despacho->status)->toBe(DispatchStatus::Cargado)
        ->and($despacho->created_by)->toBe($this->directora->id);
});

it('keeps sales to the administrative director: not the general admin nor maintenance', function (): void {
    expect($this->directora->can('viewAny', SalesDispatch::class))->toBeTrue()
        ->and($this->directora->can('create', SalesOffer::class))->toBeTrue()
        ->and($this->administrador->can('viewAny', SalesDispatch::class))->toBeFalse()
        ->and($this->mantenimiento->can('viewAny', Customer::class))->toBeFalse()
        ->and(Role::humanizeName('direccion-administrativa'))->toBe('Dirección Administrativa');

    enElPanel($this->administrador);
    expect(SalesDispatchResource::canViewAny())->toBeFalse()
        ->and(SalesOfferResource::shouldRegisterNavigation())->toBeFalse()
        ->and(CustomerResource::shouldRegisterNavigation())->toBeFalse();
});

it('lands the director on her cross table and shows the loads cycle in four numbers', function (): void {
    SalesDispatch::factory()->create(['customer_id' => $this->manuelita->id]);
    SalesDispatch::factory()->invoiced(150_000_000)->create(['customer_id' => $this->manuelita->id]);
    SalesDispatch::factory()->paid()->create(['customer_id' => $this->acepalma->id]);

    enElPanel($this->directora);

    Livewire::test(Inicio::class)->assertRedirect(CuadroCruce::getUrl());

    Livewire::test(ListSalesDispatches::class)
        ->assertOk()
        ->assertSee('En tránsito')
        ->assertSee('Por cobrar')
        ->assertSee('$ 150 M')
        ->assertCanSeeTableRecords(SalesDispatch::query()->get());

    Livewire::test(ListSalesDispatches::class, ['activeTab' => DispatchStatus::Facturado->value])
        ->assertCanSeeTableRecords(SalesDispatch::query()->where('status', DispatchStatus::Facturado->value)->get())
        ->assertCanNotSeeTableRecords(SalesDispatch::query()->where('status', '!=', DispatchStatus::Facturado->value)->get());

    Livewire::test(ListSalesOffers::class)->assertOk();
});

it('imports the Excel workbook: customers, carriers, offers and loads of oil and kernel', function (): void {
    $ruta = libroDeDespachos();

    $summary = app(DispatchWorkbookImporter::class)->import($ruta, $this->tenant->id, $this->directora);

    expect($summary)->toMatchArray(['dispatches' => 6, 'skipped' => 0])
        // BioD y Palmar de Altamira se crean; Manuelita y Acepalma ya estaban.
        ->and($summary['customers'])->toBe(2)
        ->and($summary['carriers'])->toBe(1)
        // La de la hoja, la de Manuelita que nunca se anotó y la del palmiste.
        ->and($summary['offers'])->toBe(3);

    $bioD = Customer::query()->where('name', 'BioD')->sole();
    expect($bioD->aliases)->toBe(['Bio D'])
        ->and(Customer::query()->where('name', 'Palmar de Altamira')->sole()->market)->toBe(Market::Nacional);

    // «Bio D» en el Excel es BioD: no se crea otro cliente.
    expect(SalesDispatch::query()->where('customer_id', $bioD->id)->count())->toBe(2);

    $pagado = SalesDispatch::query()->where('remission_number', '8845')->sole();
    expect($pagado->status)->toBe(DispatchStatus::Pagado)
        ->and($pagado->paid_on->toDateString())->toBe('2026-02-06')
        ->and($pagado->offer->number)->toBe('3300317158')
        ->and($pagado->carrier->name)->toBe('Suracarga')
        ->and((float) $pagado->freight_rate_per_ton)->toBe(125000.0)
        ->and((float) $pagado->arrival_acidity)->toBe(4.86);

    // «Pagado» sin fecha: pagado igual.
    expect(SalesDispatch::query()->where('remission_number', '8846')->sole()->status)->toBe(DispatchStatus::Pagado);

    // El recibo que estaba en la columna de la transportadora.
    $conRecibo = SalesDispatch::query()->where('remission_number', '9002')->sole();
    expect($conRecibo->receipt_number)->toBe('134392-1')
        ->and($conRecibo->carrier_id)->toBeNull()
        // «Pagado» sin factura queda por facturar.
        ->and($conRecibo->status)->toBe(DispatchStatus::Descargado);

    // En tránsito: salió y no ha llegado.
    expect(SalesDispatch::query()->where('remission_number', '9100')->sole()->status)->toBe(DispatchStatus::Cargado);

    // La oferta que los despachos usaban sin estar en su hoja, con las toneladas de «Tn Oferta».
    $creada = SalesOffer::query()->where('number', '4500006207')->sole();
    expect((float) $creada->contracted_tons)->toBe(400.0)
        ->and($creada->customer_id)->toBe($this->manuelita->id)
        // La de palmiste tampoco estaba en la hoja.
        ->and($summary['warnings'])->toContain('2 ofertas usadas en los despachos no estaban en la hoja de ofertas y se crearon con las toneladas de «Tn Oferta»: 4500006207, 4800016340.')
        ->and($summary['warnings'])->toContain('2 cargues tenían el número de recibo en la columna de la transportadora: quedó como recibo.')
        ->and($summary['warnings'])->toContain('1 cargues decían «Pagado» sin número de factura: quedaron por facturar.');

    // El palmiste: el número de oferta sin el «.0» y la oferta de palmiste.
    $palmiste = SalesDispatch::query()->where('product', CommercialProduct::Pko->value)->sole();
    expect($palmiste->offer->number)->toBe('4800016340')
        ->and($palmiste->offer->product)->toBe(CommercialProduct::Pko)
        ->and($palmiste->customer_id)->toBe($this->acepalma->id)
        ->and($palmiste->market)->toBe(Market::Exportacion)
        ->and((float) $palmiste->invoice_amount)->toBe(39_623_291.4);

    // Importar otra vez no repite nada.
    expect(app(DispatchWorkbookImporter::class)->import($ruta, $this->tenant->id, $this->directora))
        ->toMatchArray(['dispatches' => 0, 'offers' => 0, 'customers' => 0, 'skipped' => 6]);
});

/**
 * Un libro con la forma del de la Directora: «Proyección Mensual» (los destinos),
 * «Despacho 2026» (encabezado en la fila 3), «Almendra y PKO (Maquila)» con su tabla de
 * venta de palmiste y «Ofertas Mercantiles» (encabezado en la fila 4).
 */
/** @param  array<int, mixed>  $enTransito  columnas (desde 0) del cargue en tránsito que el libro ya completó */
it('completes the loads it already had with a newer workbook, without repeating them', function (): void {
    app(DispatchWorkbookImporter::class)->import(libroDeDespachos(), $this->tenant->id, $this->directora);
    $enTransito = SalesDispatch::query()->where('plate', 'TFK742')->sole();
    expect($enTransito->status)->toBe(DispatchStatus::Cargado);

    // Llegó, se facturó, y el Excel le puso transportadora: eso le cambia la huella.
    $fecha = fn (string $dia): DateTimeImmutable => new DateTimeImmutable($dia);
    $resumen = app(DispatchWorkbookImporter::class)->import(libroDeDespachos([3 => 'Descargado', 4 => $fecha('2026-11-18'), 8 => 'Suracarga', 9 => 1500, 10 => $fecha('2026-11-20'), 12 => 34.41, 17 => 140000000, 18 => 140000000, 29 => 4.6]), $this->tenant->id, $this->directora);

    expect($resumen)->toMatchArray(['dispatches' => 0, 'updated' => 1, 'kept' => 0])
        ->and(SalesDispatch::query()->count())->toBe(6)
        ->and($enTransito->refresh())
        ->status->toBe(DispatchStatus::Facturado)
        ->invoice_number->toBe('1500')
        ->and((float) $enTransito->arrival_weight_tons)->toBe(34.41)
        ->and($enTransito->carrier?->name)->toBe('Suracarga')
        ->and($enTransito->unloaded_on->toDateString())->toBe('2026-11-18');

    // Otra vez el mismo libro: nada cambia.
    expect(app(DispatchWorkbookImporter::class)->import(libroDeDespachos([3 => 'Descargado', 4 => $fecha('2026-11-18'), 8 => 'Suracarga', 9 => 1500, 10 => $fecha('2026-11-20'), 12 => 34.41, 17 => 140000000, 18 => 140000000, 29 => 4.6]), $this->tenant->id, $this->directora))
        ->toMatchArray(['dispatches' => 0, 'updated' => 0, 'skipped' => 6]);
});

it('keeps what was corrected by hand in Fronda when the workbook says otherwise', function (): void {
    app(DispatchWorkbookImporter::class)->import(libroDeDespachos(), $this->tenant->id, $this->directora);
    $cargue = SalesDispatch::query()->where('plate', 'XIC607')->sole();
    $cargue->update(['arrival_weight_tons' => 34.0, 'notes' => 'La báscula del cliente estaba mal']);

    $libro = libroDeDespachos();
    $resumen = app(DispatchWorkbookImporter::class)->import($libro, $this->tenant->id, $this->directora);

    expect($resumen['kept'])->toBe(1)
        ->and((float) $cargue->refresh()->arrival_weight_tons)->toBe(34.0)
        ->and($resumen['warnings'])->toContain('1 cargues tenían datos corregidos a mano en Fronda que el Excel dice distinto: se dejó lo de Fronda.');
});

it('does not bring back a load deleted in Fronda', function (): void {
    app(DispatchWorkbookImporter::class)->import(libroDeDespachos(), $this->tenant->id, $this->directora);
    SalesDispatch::query()->where('plate', 'TFK742')->sole()->delete();

    $fecha = fn (string $dia): DateTimeImmutable => new DateTimeImmutable($dia);
    app(DispatchWorkbookImporter::class)->import(libroDeDespachos([8 => 'Suracarga', 9 => 1500, 10 => $fecha('2026-11-20'), 12 => 34.41, 18 => 140000000]), $this->tenant->id, $this->directora);

    expect(SalesDispatch::query()->where('plate', 'TFK742')->count())->toBe(0)
        ->and(SalesDispatch::onlyTrashed()->where('plate', 'TFK742')->sole()->invoice_number)->toBeNull();
});

it('shares the departure weight of a truck split into several invoices, not two trips of the same truck', function (): void {
    $fecha = fn (string $dia): DateTimeImmutable => new DateTimeImmutable($dia);
    // El LGL611 del libro (7,59 tn) tiene otras dos partes; el THX486 hizo dos viajes ese día.
    $palmiste = [
        [$fecha('2026-01-13'), 'LGL611', 'Descargado', $fecha('2026-01-15'), 1542, '134026-2', 988, $fecha('2026-01-19'), 32.95, 23.00, '', 120070580, 'Pagado', $fecha('2026-01-29'), '4800016340.0', 23, 0, 'Exportación', 255000],
        [$fecha('2026-01-13'), 'LGL611', 'Descargado', $fecha('2026-01-15'), 1542, '134026-3', 989, $fecha('2026-01-19'), 32.95, 2.34, '', 12465180, 'Pagado', $fecha('2026-01-29'), '4800016340.0', 23, 0, 'Exportación', 255000],
        [$fecha('2026-01-14'), 'THX486', 'Descargado', $fecha('2026-01-15'), 1544, '', 990, $fecha('2026-01-19'), 34.31, 34.30, '', 1, 'Pagado', $fecha('2026-01-29'), '4800016340.0', 23, 0, 'Exportación', 255000],
        [$fecha('2026-01-14'), 'THX486', 'Descargado', $fecha('2026-01-15'), 1544, '', 991, $fecha('2026-01-19'), 34.31, 34.28, '', 1, 'Pagado', $fecha('2026-01-29'), '4800016340.0', 23, 0, 'Exportación', 255000],
    ];
    $libro = libroDeDespachos(palmiste: $palmiste);

    $resumen = app(DispatchWorkbookImporter::class)->import($libro, $this->tenant->id, $this->directora);

    // 32,95 × 7,59 / 32,93 y 32,95 × 23 / 32,93; la última parte completa el camión.
    expect(SalesDispatch::query()->where('plate', 'LGL611')->orderBy('invoice_number')->pluck('departure_weight_tons')->map(fn ($tons): float => (float) $tons)->all())
        ->toBe([7.59, 23.01, 2.35])
        ->and(SalesDispatch::query()->where('plate', 'THX486')->pluck('departure_weight_tons')->map(fn ($tons): float => (float) $tons)->all())
        ->toBe([34.31, 34.31])
        ->and($resumen['warnings'])->toContain('1 camiones llegaron partidos en varias facturas: el peso de salida se repartió según lo que llegó en cada parte.');

    // Importar otra vez no cambia nada.
    expect(app(DispatchWorkbookImporter::class)->import($libro, $this->tenant->id, $this->directora))
        ->toMatchArray(['dispatches' => 0, 'updated' => 0, 'kept' => 0]);
});

it('takes the truck departure for a split part that came without it', function (): void {
    // Facturas 1052 y 1403 de PKO (2026-12-11): la segunda parte traía la salida vacía o en negativo.
    $fecha = fn (string $dia): DateTimeImmutable => new DateTimeImmutable($dia);
    $palmiste = [
        [$fecha('2026-03-06'), 'SXR396', 'Descargado', $fecha('2026-03-10'), 1770, '135659-1', 1051, $fecha('2026-03-11'), 33.73, 9.18, '', 44633160, 'Pagado', $fecha('2026-03-19'), '4800016340.0', 23, 0, 'Exportación', 280000],
        [$fecha('2026-03-06'), 'SXR396', 'Descargado', $fecha('2026-03-10'), 1770, '135659-2', 1052, $fecha('2026-03-11'), '', 24.48, '', 121176000, 'Pagado', $fecha('2026-03-19'), '4800016340.0', 23, 0, 'Exportación', 280000],
        [$fecha('2026-10-16'), 'SXS057', 'Descargado', $fecha('2026-10-19'), 186, 'solutrans', 1402, $fecha('2026-10-20'), 33.89, 5.63, '', 31938990, '', '', '4800016340.0', 23, 0, 'Exportación', 280000],
        [$fecha('2026-10-16'), 'SXS057', 'Descargado', $fecha('2026-10-19'), 186, 'solutrans', 1403, $fecha('2026-10-20'), -5.06, 28.28, '', 148580292, '', '', '4800016340.0', 23, 0, 'Exportación', 280000],
        // Otra remisión: otro viaje, no se completa.
        [$fecha('2026-10-16'), 'SXS057', 'Descargado', $fecha('2026-10-20'), 189, 'solutrans', 1406, $fecha('2026-10-21'), '', 33.32, '', 175059948, '', '', '4800016340.0', 23, 0, 'Exportación', 280000],
    ];

    $resumen = app(DispatchWorkbookImporter::class)->import(libroDeDespachos(palmiste: $palmiste), $this->tenant->id, $this->directora);

    $salida = fn (string $factura): float => (float) SalesDispatch::query()->where('invoice_number', $factura)->sole()->departure_weight_tons;
    // 33,73 × 9,18 / 33,66 y el resto; 33,89 × 5,63 / 33,91 y el resto.
    expect([$salida('1051'), $salida('1052')])->toBe([9.20, 24.53])
        ->and([$salida('1402'), $salida('1403')])->toBe([5.63, 28.26])
        ->and(SalesDispatch::query()->where('invoice_number', '1406')->exists())->toBeFalse()
        ->and($resumen['warnings'])->toContain('2 partes de camión venían sin peso de salida: se tomó el del renglón de arriba, que es el mismo camión.');
});

it('completes a truck already imported whole when its missing part shows up', function (): void {
    // Así está producción: la 1051 entró con el camión entero y la 1052 se saltó.
    $fecha = fn (string $dia): DateTimeImmutable => new DateTimeImmutable($dia);
    $primera = [$fecha('2026-03-06'), 'SXR396', 'Descargado', $fecha('2026-03-10'), 1770, '135659-1', 1051, $fecha('2026-03-11'), 33.73, 9.18, '', 44633160, 'Pagado', $fecha('2026-03-19'), '4800016340.0', 23, 0, 'Exportación', 280000];
    $segunda = [$fecha('2026-03-06'), 'SXR396', 'Descargado', $fecha('2026-03-10'), 1770, '135659-2', 1052, $fecha('2026-03-11'), '', 24.48, '', 121176000, 'Pagado', $fecha('2026-03-19'), '4800016340.0', 23, 0, 'Exportación', 280000];
    $importar = fn (array $palmiste): array => app(DispatchWorkbookImporter::class)->import(libroDeDespachos(palmiste: $palmiste), $this->tenant->id, $this->directora);

    $importar([$primera]);
    expect((float) SalesDispatch::query()->where('invoice_number', '1051')->sole()->departure_weight_tons)->toBe(33.73);

    $importar([$primera, $segunda]);

    expect(SalesDispatch::query()->where('plate', 'SXR396')->orderBy('invoice_number')->pluck('departure_weight_tons')->map(fn ($tons): float => (float) $tons)->all())
        ->toBe([9.20, 24.53]);

    // La 1403 del SXS057 tenía la misma huella que la 1402, y ese día el camión hizo otro
    // viaje (la 1406, otra remisión): no puede caer sobre ese otro viaje.
    $parteUno = [$fecha('2026-10-16'), 'SXS057', 'Descargado', $fecha('2026-10-19'), 186, 'solutrans', 1402, $fecha('2026-10-20'), 33.89, 5.63, '', 31938990, '', '', '4800016340.0', 23, 0, 'Exportación', 280000];
    $parteDos = [$fecha('2026-10-16'), 'SXS057', 'Descargado', $fecha('2026-10-19'), 186, 'solutrans', 1403, $fecha('2026-10-20'), -5.06, 28.28, '', 148580292, '', '', '4800016340.0', 23, 0, 'Exportación', 280000];
    $otroViaje = [$fecha('2026-10-16'), 'SXS057', 'Descargado', $fecha('2026-10-20'), 189, 'solutrans', 1406, $fecha('2026-10-21'), 33.33, 33.32, '', 175059948, '', '', '4800016340.0', 23, 0, 'Exportación', 280000];
    $importar([$primera, $segunda, $parteUno, $otroViaje]);
    $importar([$primera, $segunda, $parteUno, $parteDos, $otroViaje]);

    expect(SalesDispatch::query()->where('plate', 'SXS057')->orderBy('invoice_number')->get(['invoice_number', 'remission_number', 'departure_weight_tons', 'arrival_weight_tons'])->map(fn (SalesDispatch $d): array => [$d->invoice_number, $d->remission_number, (float) $d->departure_weight_tons, (float) $d->arrival_weight_tons])->all())
        ->toBe([['1402', '186', 5.63, 5.63], ['1403', '186', 28.26, 28.28], ['1406', '189', 33.33, 33.32]]);
});

it('shares the departure weight of the split trucks already stored, once', function (): void {
    $parte = fn (float $llegada, string $factura): SalesDispatch => SalesDispatch::factory()->invoiced(1_000_000)->create([
        'customer_id' => $this->acepalma->id,
        'loaded_on' => '2026-02-13',
        'plate' => 'ZDA506',
        'remission_number' => '9402',
        'departure_weight_tons' => 34.61,
        'arrival_weight_tons' => $llegada,
        'invoice_number' => $factura,
        'import_snapshot' => ['departure_weight_tons' => '34.61'],
    ]);
    $primera = $parte(18.37, '1017');
    $segunda = $parte(16.18, '1016');
    $otroViaje = SalesDispatch::factory()->create(['customer_id' => $this->acepalma->id, 'loaded_on' => '2026-02-13', 'plate' => 'ZDA506', 'remission_number' => '9403', 'departure_weight_tons' => 34.61, 'arrival_weight_tons' => 34.55]);

    expect(SplitLoad::rebalanceStored())->toBe(2)
        ->and((float) $primera->refresh()->departure_weight_tons)->toBe(18.40)
        ->and((float) $segunda->refresh()->departure_weight_tons)->toBe(16.21)
        ->and($segunda->import_snapshot['departure_weight_tons'])->toBe('16.21')
        ->and($segunda->weightDifference())->toBe(0.03)
        ->and((float) $otroViaje->refresh()->departure_weight_tons)->toBe(34.61)
        ->and(SplitLoad::rebalanceStored())->toBe(0);
});

function libroDeDespachos(array $enTransito = [], array $palmiste = []): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'despachos').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($ruta);
    $fecha = fn (string $dia): DateTimeImmutable => new DateTimeImmutable($dia);

    $writer->getCurrentSheet()->setName('Proyección Mensual');
    $writer->addRow(Row::fromValues(['PROYECCIÓN DE VENTAS DE ACEITE 2026 POR CLIENTE (tn)']));
    $writer->addRow(Row::fromValues([]));
    $writer->addRow(Row::fromValues(['Cliente', 'Destino', 'ENE']));
    $writer->addRow(Row::fromValues(['Manuelita', 'Nacional', 450]));
    $writer->addRow(Row::fromValues(['Palmar de Altamira', 'Nacional', 0]));
    $writer->addRow(Row::fromValues(['BioD', 'Nacional', 0]));
    $writer->addRow(Row::fromValues(['Acepalma', 'Exportación', 166]));

    $writer->addNewSheetAndMakeItCurrent()->setName('Despacho 2026');
    $writer->addRow(Row::fromValues(['DESPACHOS DE ACEITE 2026']));
    $writer->addRow(Row::fromValues([]));
    $writer->addRow(Row::fromValues(['Fecha Cargue', '# Cargue', 'Placa', 'Estado Descargue', 'Fecha Descargue', 'Remisión', 'Recibo', 'Cliente', 'Transportadora', 'N° de Factura', 'Fecha Factura', 'Peso Salida (tn)', 'Peso Llegada (tn)', 'Dif', 'Diferencia', 'Flete ($)', 'Bon. venta aceite ($)', 'Total ($)', 'Valor Factura ($)', 'Diferencia Valor ($)', 'Estado Pago', 'Fecha Pago', 'Oferta Mercantil', 'Tn Oferta', 'Saldo (original)', 'Destino', 'Flete x tn ($)', 'Flete total ($)', 'Precio Promedio por tn ($)', 'Acidez salida (%)', 'Acidez Llegada (%)']));
    //                       A                     B   C         D             E                     F     G    H              I              J    K                     L      M      N     O     P   Q       R            S            T   U         V                     W             X    Y      Z           AA      AB  AC  AD    AE
    $writer->addRow(Row::fromValues([$fecha('2026-01-09'), '', 'XIC607', 'Descargado', $fecha('2026-01-10'), 8845, '', 'Manuelita', 'Suracarga', 980, $fecha('2026-01-14'), 34.26, 34.20, 0.06, 0.001, '', 80461, 145068670, 145149131, '', 'Pagado', $fecha('2026-02-06'), '3300317158', 400, 365.8, 'Nacional', 125000, '', '', 4.88, 4.86]));
    $writer->addRow(Row::fromValues([$fecha('2026-01-09'), '', 'SQM007', 'Descargado', $fecha('2026-01-10'), 8846, '', 'Manuelita', 'Suracarga', 982, $fecha('2026-01-14'), 32.94, 32.81, 0.13, 0.003, '', '', 139148408, 139148408, '', 'Pagado', '', '3300317158', 400, 332.99, 'Nacional', 125000, '', '', 4.96, 4.9]));
    $writer->addRow(Row::fromValues([$fecha('2026-03-02'), '', 'WXK136', 'Descargado', $fecha('2026-03-03'), 9001, '', 'Bio D', '', 1100, $fecha('2026-03-05'), 34.98, 34.92, 0.06, 0.001, '', '', 148279188, 148279188, '', '', '', '', '', '', '', '', '', '', 4.9, 4.82]));
    $writer->addRow(Row::fromValues([$fecha('2026-03-04'), '', 'USC519', 'Descargado', $fecha('2026-03-05'), 9002, '', 'BioD', '134392-1', '', '', 29.02, 29.01, 0.01, 0.0003, '', '', '', '', '', 'Pagado', '', '', '', '', 'Nacional', '', '', '', 4.86, 4.93]));
    $writer->addRow(Row::fromValues(array_replace([$fecha('2026-11-16'), '', 'TFK742', 'Cargó', '', 9100, '', 'Manuelita', '', '', '', 34.5, '', '', '', '', '', '', '', '', '', '', '4500006207', 400, '', 'Nacional', 125000, '', '', 4.5], $enTransito)));
    // Las filas vacías del final que el Excel deja con fórmulas en cero.
    $writer->addRow(Row::fromValues(['', '', '', '', '', '', '', '', '', '', '', 0, 0]));

    $writer->addNewSheetAndMakeItCurrent()->setName('Almendra y PKO (Maquila)');
    $writer->addRow(Row::fromValues(['PAJUIL — ALMENDRA: MAQUILA (TORTA) Y VENTA DE PALMISTE (PKO) 2026']));
    $writer->addRow(Row::fromValues(['MAQUILA — PRODUCCIÓN DE TORTA (Y ACEITE ESTIMADO) 2026']));
    $writer->addRow(Row::fromValues(['Fecha Cargue', 'Placa', 'Estado Descargue', 'Fecha Descargue', 'Remisión', 'Peso Salida (tn)']));
    $writer->addRow(Row::fromValues([$fecha('2026-01-03'), 'TFK742', '', $fecha('2026-01-04'), 8841, 35.47]));
    $writer->addRow(Row::fromValues(['VENTA PALMISTE (PKO) 2026 — VENTAS COMERCIALES REALES']));
    $writer->addRow(Row::fromValues(['Fecha Cargue', 'Placa', 'Estado Descargue', 'Fecha Descargue', 'Remisión', 'Transportadora', 'N° Factura', 'Fecha Factura', 'Peso Salida (tn)', 'Peso Llegada (tn)', 'Dif', 'Valor Factura ($)', 'Estado Pago', 'Fecha Pago', 'Oferta Mercantil', 'Tn Oferta', 'Saldo', 'Destino', 'Flete x tn ($)']));
    $writer->addRow(Row::fromValues([$fecha('2026-01-13'), 'LGL611', 'Descargado', $fecha('2026-01-15'), 1542, '134026-1', 987, $fecha('2026-01-19'), 32.95, 7.59, '', 39623291.4, 'Pagado', $fecha('2026-01-29'), '4800016340.0', 23, 0, 'Exportación', 255000]));

    foreach ($palmiste as $fila) {
        $writer->addRow(Row::fromValues($fila));
    }

    $writer->addRow(Row::fromValues(['RESUMEN MENSUAL 2026 (tn)']));
    $writer->addRow(Row::fromValues(['PKO (Palmiste) vendido/despachado (tn)', 169.61]));

    $writer->addNewSheetAndMakeItCurrent()->setName('Ofertas Mercantiles');
    $writer->addRow(Row::fromValues(['PAJUIL — OFERTAS MERCANTILES DE ACEITE 2026']));
    $writer->addRow(Row::fromValues(['Celdas amarillas: digite aquí una oferta mercantil NUEVA']));
    $writer->addRow(Row::fromValues([]));
    $writer->addRow(Row::fromValues(['Cliente', 'N° Oferta Mercantil', 'Tn Ofertadas (contratadas)']));
    $writer->addRow(Row::fromValues(['Manuelita', '3300317158', 400]));
    $writer->addRow(Row::fromValues(['TOTAL', '', 400]));

    $writer->close();

    return $ruta;
}

it('puts the remission first: it identifies each dispatch', function (): void {
    // Pedido 2026-12-11: la remisión es el identificador del despacho.
    enElPanel($this->directora);
    SalesDispatch::factory()->create(['customer_id' => $this->manuelita->id, 'remission_number' => '14501']);

    $columns = Livewire::test(ListSalesDispatches::class)
        ->assertTableColumnVisible('remission_number')
        ->assertSee('14501')
        ->instance()->getTable()->getColumns();

    expect(array_key_first($columns))->toBe('remission_number')
        ->and($columns['remission_number']->isToggleable())->toBeFalse();

    Livewire::test(ListSalesDispatches::class)
        ->searchTable('14501')
        ->assertCanSeeTableRecords(SalesDispatch::query()->where('remission_number', '14501')->get());
});

it('compares departure and arrival weight and acidity on each trip', function (): void {
    // Pedido 2026-12-11: una tablita fácil de ver, salida contra llegada, con la diferencia.
    enElPanel($this->directora);
    $despacho = SalesDispatch::factory()->create([
        'customer_id' => $this->manuelita->id,
        'departure_weight_tons' => 34.20,
        'arrival_weight_tons' => 34.05,
        'departure_acidity' => 3.20,
        'arrival_acidity' => 3.45,
    ]);
    $enTransito = SalesDispatch::factory()->create([
        'customer_id' => $this->manuelita->id,
        'departure_weight_tons' => 30,
        'arrival_weight_tons' => null,
        'unloaded_on' => null,
    ]);

    Livewire::test(ViewSalesDispatch::class, ['record' => $despacho->getRouteKey()])
        ->assertSeeInOrder(['Salida y llegada', 'Peso', '34,20 tn', '34,05 tn', '−0,15 tn', '−0,44 %', '−150 kg'])
        ->assertSeeInOrder(['Acidez', '3,20 %', '3,45 %', '+0,25 puntos']);

    Livewire::test(ViewSalesDispatch::class, ['record' => $enTransito->getRouteKey()])
        ->assertSeeInOrder(['30,00 tn', 'En tránsito']);

    Livewire::test(ListSalesDispatches::class)
        ->assertTableColumnStateSet('weight_change', -0.15, $despacho)
        ->assertTableColumnFormattedStateSet('weight_change', '−0,15', $despacho)
        ->assertTableColumnStateSet('weight_change', null, $enTransito);
});
