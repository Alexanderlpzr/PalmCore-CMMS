<?php

use App\Domain\Commercial\Enums\CommercialProduct;
use App\Domain\Commercial\Enums\PlanVersion;
use App\Domain\Commercial\Services\AnnualPlanService;
use App\Filament\Pages\PlanAnual;
use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\AnnualPlan;
use App\Models\AnnualPlanChange;
use App\Models\AnnualPlanCorrection;
use App\Models\Customer;
use App\Models\FruitSupplier;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolesSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * La Directora corrige el plan original ya aprobado: con motivo, por un rato, y dejando
 * anotado qué decía. La reproyección la acompaña solo donde no se había ajustado.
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

beforeEach(function (): void {
    $this->directora = ($this->entra)('direccion-administrativa');
    $this->planes = app(AnnualPlanService::class);
    $this->cliente = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Manuelita']);
    $this->proveedor = FruitSupplier::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'La Reserva']);

    $this->original = $this->planes->createOriginal($this->tenant->id, 2026, $this->directora);
    $this->planes->setSale($this->original, $this->cliente->id, CommercialProduct::Cpo, 3, 340, $this->directora);
    $this->planes->setSale($this->original, $this->cliente->id, CommercialProduct::Cpo, 4, 100, $this->directora);
    $this->planes->setFruit($this->original, $this->proveedor->id, 3, 500, $this->directora);
    $this->reproyeccion = $this->planes->approve($this->original, $this->directora);

    $this->venta = fn (AnnualPlan $plan, int $mes): ?float => ($v = $plan->sales()->where('customer_id', $this->cliente->id)->where('month', $mes)->value('tons')) === null ? null : (float) $v;
    $this->pantalla = fn () => Livewire::test(PlanAnual::class, ['year' => 2026, 'version' => 'original', 'tab' => 'ventas']);
});

it('keeps the approved original frozen until a correction is opened', function (): void {
    ($this->pantalla)()
        ->assertActionVisible('corregir')
        ->call('guardarVenta', $this->cliente->id, 'cpo', 3, '34');

    expect(($this->venta)($this->original, 3))->toBe(340.0)
        ->and(AnnualPlanChange::count())->toBe(0);
});

it('asks for the reason', function (): void {
    ($this->pantalla)()
        ->callAction('corregir', data: ['reason' => '', 'mirrors' => true])
        ->assertHasActionErrors(['reason' => 'required']);

    expect(AnnualPlanCorrection::count())->toBe(0);
});

it('corrects sales, fruit, plant and opening oil, notes each one and closes again', function (): void {
    $pantalla = ($this->pantalla)()
        ->callAction('corregir', data: ['reason' => 'En marzo se digitó 340 y eran 34', 'mirrors' => true])
        ->assertHasNoActionErrors()
        ->assertSee('Está corrigiendo el plan original')
        ->call('guardarVenta', $this->cliente->id, 'cpo', 3, '34')
        ->call('guardarFruta', $this->proveedor->id, 3, '50')
        ->call('guardarParametro', 'tea_percent', 3, '23,5')
        ->call('guardarInventarioInicial', '120');

    expect(($this->venta)($this->original, 3))->toBe(34.0)
        ->and((float) $this->original->fruit()->value('tons'))->toBe(50.0)
        ->and((float) $this->original->months()->where('month', 3)->value('tea_percent'))->toBe(23.5)
        ->and((float) $this->original->refresh()->opening_oil_tons)->toBe(120.0)
        // La reproyección tenía las mismas cifras: también se corrigió.
        ->and(($this->venta)($this->reproyeccion, 3))->toBe(34.0)
        ->and((float) $this->reproyeccion->refresh()->opening_oil_tons)->toBe(120.0);

    $cambio = AnnualPlanChange::where('annual_plan_id', $this->original->id)->where('label', 'like', 'Ventas%')->sole();
    expect($cambio->label)->toContain('Manuelita')
        ->and($cambio->month)->toBe(3)
        ->and($cambio->old_value)->toBe(340.0)
        ->and($cambio->new_value)->toBe(34.0)
        ->and($cambio->user_id)->toBe($this->directora->id)
        ->and($cambio->correction->reason)->toBe('En marzo se digitó 340 y eran 34');

    $pantalla->callAction('terminar')
        ->assertSet('tab', 'cambios')
        ->assertSee('En marzo se digitó 340 y eran 34')
        ->assertSee('340,00')
        ->assertActionVisible('corregir')
        ->call('guardarVenta', $this->cliente->id, 'cpo', 3, '99');

    expect(($this->venta)($this->original, 3))->toBe(34.0)
        ->and(AnnualPlanCorrection::sole()->closed_at)->not->toBeNull();
});

it('does not step on what the reprojection already adjusted', function (): void {
    $this->planes->setSale($this->reproyeccion, $this->cliente->id, CommercialProduct::Cpo, 3, 60, $this->directora);

    ($this->pantalla)()
        ->callAction('corregir', data: ['reason' => 'Estaba mal digitado', 'mirrors' => true])
        ->call('guardarVenta', $this->cliente->id, 'cpo', 3, '34')
        ->call('guardarVenta', $this->cliente->id, 'cpo', 4, '');

    expect(($this->venta)($this->original, 3))->toBe(34.0)
        ->and(($this->venta)($this->reproyeccion, 3))->toBe(60.0)
        ->and(($this->venta)($this->original, 4))->toBeNull()
        ->and(($this->venta)($this->reproyeccion, 4))->toBeNull();
});

it('leaves the reprojection alone when asked to', function (): void {
    ($this->pantalla)()
        ->callAction('corregir', data: ['reason' => 'Estaba mal digitado', 'mirrors' => false])
        ->call('guardarVenta', $this->cliente->id, 'cpo', 3, '34');

    expect(($this->venta)($this->original, 3))->toBe(34.0)
        ->and(($this->venta)($this->reproyeccion, 3))->toBe(340.0);
});

it('closes the correction when the version or the year changes', function (string $campo, mixed $valor): void {
    ($this->pantalla)()
        ->callAction('corregir', data: ['reason' => 'Estaba mal digitado', 'mirrors' => true])
        ->set($campo, $valor);

    expect(AnnualPlanCorrection::sole()->closed_at)->not->toBeNull();
})->with([['version', 'reproyeccion'], ['year', 2027]]);

it('only serves whoever opened it, for that plan and for a while', function (): void {
    $correccion = $this->planes->openCorrection($this->original, 'Estaba mal digitado', true, $this->directora);
    $otra = User::factory()->create();

    expect($correccion->allows($this->original, $this->directora))->toBeTrue()
        ->and($correccion->allows($this->original, $otra))->toBeFalse()
        ->and($correccion->allows($this->reproyeccion, $this->directora))->toBeFalse()
        ->and(fn () => $this->planes->setSale($this->original, $this->cliente->id, CommercialProduct::Cpo, 3, 1, $otra, $correccion))->toThrow(DomainException::class);

    $this->travel(AnnualPlanCorrection::HOURS_OPEN + 1)->hours();
    expect($correccion->allows($this->original, $this->directora))->toBeFalse();
});

it('cannot be forced from the browser', function (): void {
    $correccion = $this->planes->openCorrection($this->original, 'Estaba mal digitado', true, $this->directora);

    expect(fn () => ($this->pantalla)()->set('correctionId', $correccion->id))->toThrow(Exception::class);
});

it('is not offered for the draft nor for the reprojection, nor to anyone else', function (): void {
    ($this->pantalla)()->set('version', 'reproyeccion')->assertActionHidden('corregir');

    $borrador = $this->planes->createOriginal($this->tenant->id, 2027, $this->directora);
    expect(fn () => $this->planes->openCorrection($borrador, 'No hace falta', true, $this->directora))->toThrow(DomainException::class);

    ($this->entra)('auxiliar-direccion-administrativa');
    expect(PlanAnual::canAccess())->toBeFalse();
});

it('notes the everyday adjustments of the reprojection, but not the filling of the draft', function (): void {
    expect(AnnualPlanChange::count())->toBe(0);

    Livewire::test(PlanAnual::class, ['year' => 2026, 'version' => 'reproyeccion', 'tab' => 'ventas'])
        ->call('guardarVenta', $this->cliente->id, 'cpo', 4, '120')
        // La misma cifra no es un cambio.
        ->call('guardarVenta', $this->cliente->id, 'cpo', 4, '120,00');

    expect(AnnualPlanChange::sole())
        ->annual_plan_id->toBe($this->reproyeccion->id)
        ->annual_plan_correction_id->toBeNull()
        ->old_value->toBe(100.0)
        ->new_value->toBe(120.0)
        ->and($this->planes->find($this->tenant->id, 2026, PlanVersion::Original)->approved_at)->not->toBeNull();
});
