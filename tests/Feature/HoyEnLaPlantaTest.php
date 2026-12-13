<?php

use App\Domain\Analytics\Services\ProductionCalendarService;
use App\Filament\Pages\Energia;
use App\Filament\Pages\Inicio;
use App\Filament\Pages\MaintenanceCalendar;
use App\Filament\Resources\MeterReadings\Pages\ListMeterReadings;
use App\Filament\Resources\ProductionCalendar\Pages\CapturaDiaria;
use App\Models\Plant;
use App\Models\ProductionCalendarDay;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/**
 * El servidor corre en UTC: desde las 7 de la noche de Bogotá, para él ya es mañana. El
 * turno de noche abría Producción diaria y Energía en el día siguiente, y lo que anotaba
 * quedaba en la fecha equivocada (2026-12-12).
 */
beforeEach(function (): void {
    // Sábado 12 de diciembre, 8 de la noche en la planta; domingo 13 en el servidor.
    $this->travelTo(Carbon::parse('2026-12-13 01:00:00', 'UTC'));

    $this->seed(PermissionSeeder::class);
    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Bogota']);
    $this->plant = Plant::factory()->create(['tenant_id' => $this->tenant->id]);

    $this->user = User::factory()->create(['is_active' => true, 'is_super_admin' => true]);
    $this->user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);

    setPermissionsTeamId($this->tenant->id);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->tenant);
});

it('la producción del turno de noche queda en el día de la planta', function (): void {
    Livewire::test(CapturaDiaria::class)
        ->assertSet('data.calendar_date', '2026-12-12')
        ->assertActionHidden('nextDay')
        ->assertActionHidden('today')
        ->set('data.programmed_hours', 22)
        ->set('data.processed_tons', 288)
        ->call('save')
        ->assertHasNoErrors();

    expect(ProductionCalendarDay::query()->sole()->calendar_date->toDateString())->toBe('2026-12-12');
});

it('no deja anotar la producción de un día que en la planta no ha llegado', function (): void {
    Livewire::test(CapturaDiaria::class)
        ->set('data.calendar_date', '2026-12-13')
        ->set('data.programmed_hours', 22)
        ->set('data.processed_tons', 288)
        ->call('save')
        ->assertHasErrors('data.calendar_date');
});

it('la ronda de energía abre en el día de la planta', function (): void {
    Livewire::test(Energia::class)
        ->assertSet('data.reading_date', '2026-12-12')
        ->assertActionHidden('nextDay');
});

it('la ronda de horómetros abre en el día de la planta', function (): void {
    Livewire::test(ListMeterReadings::class)
        ->call('selectTab', 'diario')
        ->call('goToToday')
        ->assertSet('anchor', '2026-12-12');
});

it('la tabla del mes no pinta el día que en la planta no ha llegado', function (): void {
    $month = app(ProductionCalendarService::class)->month($this->plant, Carbon::parse('2026-12-05'));

    expect(collect($month['days'])->pluck('date')->last())->toBe('2026-12-12');
});

it('Inicio saluda con la hora y la fecha de la planta', function (): void {
    Livewire::test(Inicio::class)
        ->assertSee('Buenas noches')
        ->assertSee('sábado, 12 de diciembre de 2026')
        ->assertDontSee('domingo, 13 de diciembre de 2026');
});

it('el calendario de mantenimiento sigue en el mes de la planta la última noche del mes', function (): void {
    $this->travelTo(Carbon::parse('2027-01-01 01:00:00', 'UTC'));

    Livewire::test(MaintenanceCalendar::class)->assertSet('month', '2026-12');
});

it('usa la zona de la empresa, no siempre la de Colombia', function (): void {
    $this->tenant->update(['timezone' => 'Europe/Madrid']);

    expect(plant_today()->toDateString())->toBe('2026-12-13');
});
