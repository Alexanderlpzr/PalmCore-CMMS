<?php

use App\Domain\Assets\Enums\PlantSection;
use App\Domain\Assets\Enums\ReportedStoppageType;
use App\Domain\Assets\Enums\StoppageReason;
use App\Filament\Resources\Downtime\Pages\CreateDowntimeEvent;
use App\Filament\Resources\Downtime\Pages\EditDowntimeEvent;
use App\Filament\Resources\Downtime\Pages\ListDowntimeEvents;
use App\Filament\Resources\Maintenance\IssueReport\Pages\ListIssueReports;
use App\Filament\Widgets\Lists\WorkOrderKpis;
use App\Models\Announcement;
use App\Models\Equipment;
use App\Models\EquipmentDowntimeEvent;
use App\Models\EquipmentIssueReport;
use App\Models\Plant;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkPermit;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * El servidor corre en UTC, cinco horas por delante de la planta. A las 8 de la mañana el
 * formulario de paros proponía la 1 de la tarde y las listas mostraban así lo recién creado
 * (2026-12-13). Las horas tecleadas se guardan como las marca el reloj de la planta; las que
 * pone el servidor se convierten al mostrarlas.
 */
beforeEach(function (): void {
    // 8 de la mañana en la planta, 1 de la tarde en el servidor.
    $this->travelTo(Carbon::parse('2026-12-13 13:00:00', 'UTC'));

    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Bogota']);
    $this->plant = Plant::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->equipment = Equipment::factory()->create(['tenant_id' => $this->tenant->id, 'plant_id' => $this->plant->id]);
    $this->user = User::factory()->create(['is_active' => true, 'is_super_admin' => true]);
    $this->user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);

    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->tenant);
});

function paroTecleado(string $hora): EquipmentDowntimeEvent
{
    return EquipmentDowntimeEvent::factory()->create([
        'tenant_id' => test()->tenant->id,
        'plant_id' => test()->plant->id,
        'equipment_id' => test()->equipment->id,
        'started_at' => $hora,
        'ended_at' => null,
        'duration_minutes' => null,
    ]);
}

it('el formulario de paros propone la hora de la planta', function (): void {
    expect(Livewire::test(CreateDowntimeEvent::class)->get('data.started_at'))->toStartWith('2026-12-13 08:00');
});

it('la hora tecleada se ve, se edita y se guarda tal como se escribió', function (): void {
    $paro = paroTecleado('2026-12-13 06:30:00');

    Livewire::test(ListDowntimeEvents::class)
        ->assertTableColumnFormattedStateSet('started_at', '13/12/2026 06:30', $paro);

    Livewire::test(EditDowntimeEvent::class, ['record' => $paro->getRouteKey()])
        ->assertFormFieldExists('started_at', fn (DateTimePicker $field): bool => str_starts_with((string) $field->getState(), '2026-12-13 06:30'))
        ->fillForm(['section' => PlantSection::cases()[0]->value, 'reported_type' => ReportedStoppageType::Scheduled->value])
        ->fillForm(['stoppage_reason' => StoppageReason::MantenimientoProgramado->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($paro->refresh()->started_at->format('H:i'))->toBe('06:30');
});

it('lo que pone el servidor se muestra y se filtra con la hora de la planta', function (): void {
    // Reportado ayer a las 9 p. m. en la planta: en el servidor ya era hoy.
    $reporte = EquipmentIssueReport::factory()->create([
        'tenant_id' => $this->tenant->id, 'equipment_id' => $this->equipment->id, 'created_at' => '2026-12-13 02:00:00',
    ]);

    Livewire::test(ListIssueReports::class)
        ->filterTable('periodo', ['preset' => 'rango', 'desde' => '2026-12-12', 'hasta' => '2026-12-12'])
        ->assertCanSeeTableRecords([$reporte])
        ->assertTableColumnFormattedStateSet('created_at', '12/12/2026 21:00', $reporte);
});

it('la aplicación manda y recibe momentos exactos', function (): void {
    auth()->forgetGuards();
    $token = $this->user->createToken('horas', ['*']);
    $token->accessToken->forceFill(['tenant_id' => $this->tenant->id])->save();
    $headers = ['Authorization' => 'Bearer '.$token->plainTextToken, 'Accept' => 'application/json'];
    $paro = ['equipment_id' => $this->equipment->id, 'stoppage_category' => 'mechanical', 'affects_production' => true];

    $this->withHeaders($headers)
        ->postJson('/api/v1/downtime-events', [...$paro, 'started_at' => '2026-12-13T11:15:00.000Z', 'ended_at' => '2026-12-13T12:00:00.000Z'])
        ->assertCreated()
        ->assertJsonPath('data.started_at', '2026-12-13T11:15:00.000000Z');

    $this->withHeaders($headers)
        ->postJson('/api/v1/downtime-events', [...$paro, 'started_at' => '2026-12-13 07:30'])
        ->assertCreated()
        ->assertJsonPath('data.started_at', '2026-12-13T12:30:00.000000Z');

    expect(EquipmentDowntimeEvent::query()->orderBy('started_at')->get()->map(fn ($e) => $e->started_at->format('H:i'))->all())
        ->toBe(['06:15', '07:30']);
});

it('lo planificado vence a su hora y no cinco horas antes', function (): void {
    $orden = fn (string $fin): WorkOrder => WorkOrder::factory()->create([
        'tenant_id' => $this->tenant->id, 'equipment_id' => $this->equipment->id, 'planned_end_at' => $fin,
    ]);
    $orden('2026-12-13 10:00:00');

    $vencidas = fn (): string => collect(Livewire::test(WorkOrderKpis::class)->viewData('tiles'))->firstWhere('label', 'Vencidas')['value'];

    expect((int) $vencidas())->toBe(0);

    $orden('2026-12-13 07:59:00');
    expect((int) $vencidas())->toBe(1);
});

it('un permiso y un comunicado rigen desde la hora que se les puso', function (): void {
    $permiso = new WorkPermit(['valid_from' => '2026-12-13 07:00:00', 'valid_until' => '2026-12-13 09:00:00']);
    $comunicado = Announcement::factory()->create([
        'tenant_id' => $this->tenant->id, 'is_active' => true, 'published_at' => '2026-12-13 10:00:00', 'expires_at' => null,
    ]);

    expect($permiso->isExpired())->toBeFalse()
        ->and(Announcement::query()->published()->count())->toBe(0);

    $this->travelTo(Carbon::parse('2026-12-13 15:00:00', 'UTC'));

    expect($permiso->isExpired())->toBeTrue()
        ->and(Announcement::query()->published()->pluck('id')->all())->toBe([$comunicado->id]);
});

it('señala lo guardado con la hora del servidor y no cambia nada', function (): void {
    $bueno = paroTecleado('2026-12-13 06:30:00');
    $bueno->update(['ended_at' => '2026-12-13 07:00:00']);
    $errado = paroTecleado('2026-12-13 13:00:00');

    $this->artisan('plant:suspicious-hours', ['--tenant' => $this->tenant->slug])
        ->expectsOutputToContain('Paros: inicio: 1')
        ->expectsOutputToContain($errado->id)
        ->doesntExpectOutputToContain($bueno->id)
        ->assertSuccessful();

    expect($errado->refresh()->started_at->format('H:i'))->toBe('13:00');
});
