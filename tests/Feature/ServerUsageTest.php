<?php

use App\Domain\Platform\Enums\HealthStatus;
use App\Domain\Platform\Enums\UsagePeriod;
use App\Domain\Platform\Services\ServerMeasurementService;
use App\Domain\Platform\Services\ServerProbe;
use App\Domain\Platform\Services\ServerUsageReport;
use App\Domain\Platform\Services\StorageUsageService;
use App\Domain\Platform\Services\SystemHealthService;
use App\Filament\Platform\Pages\ServerPage;
use App\Models\Equipment;
use App\Models\ServerSample;
use App\Models\StorageUsage;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserActivity;
use App\Models\WorkOrder;
use App\Services\ImpersonationService;
use App\Support\ServerUnits;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * El panel del servidor.
 *
 * Lo que se prueba sobre todo es que las cifras sumen: que el reparto del disco dé lo que
 * de verdad está ocupado, que el trabajo de la gente no se cuente como trabajo de fondo, y
 * que lo que no se pudo medir se diga en vez de salir en cero.
 */

const GIGA = 1024 ** 3;

beforeEach(function (): void {
    // Los otros dos discos que se recorren: sin esto contaría los archivos del equipo.
    Storage::fake('local');
    Storage::fake('reports');
});

/** Guardado y vuelto a leer, como llega de una sesión de verdad. */
function superadminGuardado(): User
{
    return User::factory()->create(['is_super_admin' => true, 'is_active' => true])->fresh();
}

/** Un servidor que responde lo que se le diga, sin mirar la máquina donde corre la prueba. */
function servidorMide(array $lecturas): void
{
    test()->partialMock(ServerProbe::class, function ($probe) use ($lecturas): void {
        foreach ($lecturas + ['disk' => ['total' => 48 * GIGA, 'used' => 20 * GIGA], 'memory' => null, 'cpu' => null, 'hostReport' => null] as $metodo => $valor) {
            $probe->shouldReceive($metodo)->andReturn($valor);
        }
        $probe->shouldReceive('directorySize')->andReturn(0);
    });
}

/** @param array<string, array{0: string, 1: float}> $contenedores nombre => [id, segundos de procesador] */
function informeDelServidor(array $contenedores = [], array $otros = []): array
{
    return $otros + [
        'measured_at' => now()->timestamp,
        'images_bytes' => 2 * GIGA,
        'build_cache_bytes' => 10 * GIGA,
        'log_bytes' => GIGA,
        'containers' => array_map(
            fn (array $c): array => ['id' => $c[0], 'cpu_seconds' => $c[1], 'memory_bytes' => 100 * 1024 ** 2],
            $contenedores,
        ),
    ];
}

function medirServidor(array $lecturas): ServerSample
{
    servidorMide($lecturas);

    return app(ServerMeasurementService::class)->measure();
}

function actividadDe(User $user, ?Tenant $tenant, int $cpuMs, int $solicitudes = 1, ?string $fecha = null): void
{
    $fecha ??= now(UsagePeriod::TIMEZONE)->toDateString();

    UserActivity::query()->insert([
        'id' => "{$fecha}|{$tenant?->id}|{$user->id}",
        'date' => $fecha,
        'tenant_id' => $tenant?->id,
        'user_id' => $user->id,
        'requests' => $solicitudes,
        'cpu_ms' => $cpuMs,
        'last_at' => now(),
    ]);
}

// ── La medición ──────────────────────────────────────────────────────────────

it('dice cuánto trabajó el procesador entre una medición y la siguiente', function (): void {
    $this->freezeTime();
    $primera = medirServidor(['cpu' => ['busy' => 1_000.0, 'total' => 10_000.0]]);
    $this->travel(15)->minutes();
    $segunda = medirServidor(['cpu' => ['busy' => 1_225.0, 'total' => 10_900.0]]);

    // La primera no tiene contra qué restar: no es lo mismo que haber estado quieto.
    expect($primera->cpu_percent)->toBeNull()
        ->and($segunda->cpu_percent)->toBe(25.0)
        ->and($segunda->cpu_seconds)->toBe(225.0)
        ->and($segunda->interval_seconds)->toBe(900);
});

it('no se confunde cuando el servidor se reinicia y su contador vuelve a cero', function (): void {
    medirServidor(['cpu' => ['busy' => 50_000.0, 'total' => 900_000.0]]);
    $despues = medirServidor(['cpu' => ['busy' => 30.0, 'total' => 120.0]]);

    expect($despues->cpu_percent)->toBe(25.0)
        ->and($despues->cpu_seconds)->toBe(30.0);
});

it('cuenta lo que gastó cada servicio, también después de publicar una versión nueva', function (): void {
    medirServidor(['hostReport' => informeDelServidor(['app' => ['viejo', 500.0], 'postgres' => ['pg', 100.0]])]);
    $sample = medirServidor(['hostReport' => informeDelServidor(['app' => ['nuevo', 40.0], 'postgres' => ['pg', 130.0]])]);

    expect($sample->services['app']['cpu_seconds'])->toEqual(40)
        ->and($sample->services['postgres']['cpu_seconds'])->toEqual(30);
});

it('no pierde el trabajo de un servicio cuando el informe del servidor falta una vez', function (): void {
    medirServidor(['hostReport' => informeDelServidor(['postgres' => ['pg', 100.0]])]);
    $sinInforme = medirServidor(['hostReport' => null]);
    $siguiente = medirServidor(['hostReport' => informeDelServidor(['postgres' => ['pg', 160.0]])]);

    expect($sinInforme->services)->toBe([])
        ->and($siguiente->services['postgres']['cpu_seconds'])->toEqual(60);
});

it('reparte el disco de forma que todo sume lo que está en uso', function (): void {
    Storage::disk('local')->put('pajuil-cmms/2026-12-13-01-00-05.zip', str_repeat('x', 5000));
    Storage::disk('local')->put('livewire-tmp/subida.xlsx', str_repeat('x', 300));
    Storage::disk(persistent_disk())->put('work-order-photos/foto.jpg', str_repeat('x', 2000));

    $sample = medirServidor(['hostReport' => informeDelServidor()]);

    expect($sample->disk_breakdown)
        ->toMatchArray(['user_files' => 2000, 'backups' => 5000, 'temporary' => 300, 'application' => 2 * GIGA, 'deploy_cache' => 10 * GIGA, 'logs' => GIGA])
        ->and(array_sum($sample->disk_breakdown))->toBe(20 * GIGA);
});

it('no inventa un cero para la caché de los despliegues cuando nadie la midió', function (): void {
    expect(medirServidor(['hostReport' => null])->disk_breakdown)
        ->not->toHaveKeys(['application', 'deploy_cache'])
        ->toHaveKey('system');
});

it('borra las mediciones de hace más de tres meses', function (): void {
    ServerSample::factory()->create(['measured_at' => now()->subDays(96)]);
    $vigente = ServerSample::factory()->create(['measured_at' => now()->subDays(90)]);
    actividadDe(User::factory()->create(), null, 10, fecha: now()->subDays(100)->toDateString());

    $nueva = medirServidor([]);

    expect(ServerSample::query()->pluck('id')->all())->toEqualCanonicalizing([$vigente->id, $nueva->id])
        ->and(UserActivity::query()->count())->toBe(0);
});

// ── El informe que llega del servidor ────────────────────────────────────────

it('lee el informe del servidor y los tamaños como los escribe Docker', function (): void {
    Storage::disk('local')->put(ServerProbe::REPORT_PATH, json_encode([
        'measured_at' => now()->timestamp,
        'docker' => [
            ['Type' => 'Images', 'Size' => '1.797GB', 'Reclaimable' => '0B (0%)'],
            ['Type' => 'Build Cache', 'Size' => '12.74GB', 'Reclaimable' => '9.979GB'],
        ],
        'containers' => ['app' => ['id' => 'ff165b0af1e2', 'cpu_usec' => 12_500_000, 'memory_bytes' => 87_728_128]],
        'log_bytes' => 946_000_000,
    ]));

    expect((new ServerProbe)->hostReport())->toMatchArray([
        'images_bytes' => 1_797_000_000,
        'build_cache_bytes' => 9_979_000_000,
        'log_bytes' => 946_000_000,
        'containers' => ['app' => ['id' => 'ff165b0af1e2', 'cpu_seconds' => 12.5, 'memory_bytes' => 87_728_128]],
    ]);
});

it('no da por bueno un informe viejo, dañado o que no está', function (?string $contenido): void {

    if ($contenido !== null) {
        Storage::disk('local')->put(ServerProbe::REPORT_PATH, $contenido);
    }

    expect((new ServerProbe)->hostReport())->toBeNull();
})->with([
    'no está' => [null],
    'dañado' => ['{"measured_at": 17'],
    'de hace una hora' => [fn (): string => json_encode(['measured_at' => now()->subHour()->timestamp])],
]);

// ── De quién son los archivos ────────────────────────────────────────────────

it('sabe de qué empresa y de quién es cada archivo', function (): void {
    $tenant = Tenant::factory()->create();
    [$abre, $cierra] = User::factory()->count(2)->create();
    WorkOrder::factory()->create([
        'tenant_id' => $tenant->id,
        'equipment_id' => Equipment::factory()->create(['tenant_id' => $tenant->id])->id,
        'created_by' => $abre->id,
        'completed_by' => $cierra->id,
        'before_photos' => ['work-order-photos/a.jpg', 'work-order-photos/b.jpg'],
        'after_photos' => ['work-order-photos/c.jpg'],
    ]);
    StorageUsage::query()->delete();
    Storage::fake(persistent_disk());
    $disk = Storage::disk(persistent_disk());
    $disk->put('work-order-photos/a.jpg', str_repeat('x', 100));
    $disk->put('work-order-photos/b.jpg', str_repeat('x', 50));
    $disk->put('work-order-photos/c.jpg', str_repeat('x', 30));
    // Nadie lo reclama, pero la carpeta dice de qué empresa es.
    $disk->put("equipment-qr/{$tenant->id}/qr.png", str_repeat('x', 7));
    $disk->put('login/fondo.jpg', str_repeat('x', 3));

    app(StorageUsageService::class)->measure();

    $filas = StorageUsage::query()->get()->map(fn (StorageUsage $u): array => [$u->tenant_id, $u->user_id, $u->kind, $u->bytes, $u->files]);

    expect($filas->all())->toEqualCanonicalizing([
        [$tenant->id, $abre->id, 'Órdenes de trabajo', 150, 2],
        [$tenant->id, $cierra->id, 'Órdenes de trabajo', 30, 1],
        [$tenant->id, null, 'Códigos QR', 7, 1],
        [null, null, 'Portadas y avisos', 3, 1],
    ]);
});

it('rehace el reparto en vez de sumarle al anterior', function (): void {
    Storage::disk(persistent_disk())->put('login/fondo.jpg', 'xyz');

    app(StorageUsageService::class)->measure();
    app(StorageUsageService::class)->measure();

    expect(StorageUsage::query()->sum('files'))->toEqual(1);
});

// ── Lo que le pide cada persona ──────────────────────────────────────────────

it('suma las solicitudes del día de cada persona en una sola fila', function (): void {
    $user = superadminGuardado();

    $this->actingAs($user)->get('/platform/servidor')->assertOk();
    $this->actingAs($user)->get('/platform/servidor')->assertOk();

    $fila = UserActivity::query()->where('user_id', $user->id)->sole();

    expect($fila->requests)->toBe(2)
        ->and($fila->tenant_id)->toBeNull()
        ->and($fila->date->toDateString())->toBe(now(UsagePeriod::TIMEZONE)->toDateString());
});

it('anota la empresa en la que estaba trabajando', function (): void {
    $tenant = Tenant::factory()->create();
    $user = superadminGuardado();

    $this->followingRedirects()->actingAs($user)->get("/admin/{$tenant->slug}")->assertOk();

    expect(UserActivity::query()->where('user_id', $user->id)->sole()->tenant_id)->toBe($tenant->id);
});

it('le cuenta al superadministrador lo que hace entrando como otra persona', function (): void {
    $super = superadminGuardado();
    $dueno = User::factory()->create(['is_active' => true])->fresh();

    $this->actingAs($dueno)
        ->withSession([ImpersonationService::SESSION_KEY => ['impersonator_id' => $super->id]])
        ->get('/platform');

    expect(UserActivity::query()->pluck('user_id')->all())->toBe([$super->id]);
});

it('no anota nada de quien no ha entrado', function (): void {
    $this->get('/admin/login')->assertOk();

    expect(UserActivity::query()->count())->toBe(0);
});

// ── Lo que se cuenta ─────────────────────────────────────────────────────────

it('separa el trabajo de la gente del de las tareas de fondo, y todo suma lo que trabajó la máquina', function (): void {
    ServerSample::factory()->create([
        'cpu_seconds' => 200,
        'services' => [
            'app' => ['cpu_seconds' => 90, 'memory_bytes' => 0],
            'postgres' => ['cpu_seconds' => 40, 'memory_bytes' => 0],
            'redis' => ['cpu_seconds' => 6, 'memory_bytes' => 0],
            'caddy' => ['cpu_seconds' => 4, 'memory_bytes' => 0],
        ],
    ]);
    actividadDe(User::factory()->create(), null, cpuMs: 50_000);

    $cpu = app(ServerUsageReport::class)->cpu(UsagePeriod::Today);

    expect(collect($cpu['rows'])->pluck('seconds', 'label')->map(fn ($s): int => (int) $s)->all())->toEqualCanonicalizing([
        'Personas usando la plataforma' => 50,
        'Tareas en segundo plano' => 40,
        'Base de datos' => 40,
        'Caché y entrada web' => 10,
        'Despliegues y sistema operativo' => 60,
    ])->and($cpu['seconds'])->toBe(200.0);
});

it('junta lo que no puede separar cuando falta el informe del servidor', function (): void {
    ServerSample::factory()->create(['cpu_seconds' => 100, 'services' => []]);

    expect(collect(app(ServerUsageReport::class)->cpu(UsagePeriod::Today)['rows'])->pluck('label')->all())
        ->toBe(['Todo lo demás', 'Personas usando la plataforma']);
});

it('pesa cada medición por lo que duró al promediar el procesador', function (): void {
    $this->travelTo(now(UsagePeriod::TIMEZONE)->setTime(15, 0));
    ServerSample::factory()->create(['measured_at' => now()->subHour(), 'interval_seconds' => 900, 'cpu_percent' => 10]);
    ServerSample::factory()->create(['measured_at' => now(), 'interval_seconds' => 100, 'cpu_percent' => 100]);

    expect(app(ServerUsageReport::class)->cpu(UsagePeriod::Today)['busy_percent'])->toBe(19.0);
});

it('calcula en cuántos días se llena el disco, y lo calla cuando no puede saberlo', function (): void {
    $report = app(ServerUsageReport::class);
    // La caché de los despliegues sube y baja sola: no puede mover el pronóstico.
    $conDisco = fn (int $haceDias, int $guardado, int $cache) => ServerSample::factory()->create([
        'measured_at' => now()->subDays($haceDias),
        'disk_total' => 48 * GIGA,
        'disk_used' => ($guardado + $cache) * GIGA,
        'disk_breakdown' => ['deploy_cache' => $cache * GIGA],
    ]);

    $conDisco(3, 9, cache: 12);
    $conDisco(0, 10, cache: 10);
    expect($report->forecast())->toBeNull();

    // Un giga cada tres días desde hace nueve: quedan 28.
    $conDisco(9, 7, cache: 2);
    $conDisco(6, 8, cache: 5);
    expect($report->forecast()['days'])->toBe(84);

    ServerSample::query()->update(['disk_used' => 20 * GIGA, 'disk_breakdown' => ['deploy_cache' => 10 * GIGA]]);
    expect($report->forecast()['days'])->toBeNull();
});

// ── El aviso ─────────────────────────────────────────────────────────────────

it('avisa antes de que el disco se llene', function (int $usado, HealthStatus $estado): void {
    servidorMide(['disk' => ['total' => 100 * GIGA, 'used' => $usado * GIGA]]);

    $check = collect(app(SystemHealthService::class)->checks())->firstWhere('key', 'disk_space');

    expect($check['status'])->toBe($estado)
        ->and($check['value'])->toBe("{$usado} % usado");
})->with([
    'con espacio' => [79, HealthStatus::Ok],
    'llenándose' => [80, HealthStatus::Warning],
    'casi lleno' => [95, HealthStatus::Critical],
]);

// ── La página ────────────────────────────────────────────────────────────────

describe('la página', function (): void {
    beforeEach(function (): void {
        Filament::setCurrentPanel(Filament::getPanel('platform'));
        $this->actingAs(superadminGuardado());
    });

    it('explica qué falta cuando nadie ha medido, y mide al pedirlo', function (): void {
        servidorMide(['memory' => ['total' => 2 * GIGA, 'used' => GIGA], 'hostReport' => informeDelServidor(['app' => ['a', 1.0]])]);

        Livewire::test(ServerPage::class)
            ->assertSee('Todavía no hay mediciones')
            ->callAction('measure')
            ->assertDontSee('Todavía no hay mediciones')
            ->assertSee('Caché de los despliegues')
            ->assertSee('10 GB')
            ->assertSee('Memoria en uso');
    });

    it('avisa que falta el informe del servidor', function (): void {
        medirServidor(['hostReport' => null]);

        Livewire::test(ServerPage::class)->assertSee('Falta el informe del programa que mide desde el servidor');
    });

    it('muestra el uso de cada empresa y de cada persona en el período elegido', function (): void {
        medirServidor([]);
        $tenant = Tenant::factory()->create(['name' => 'Extractora El Roble']);
        $activa = User::factory()->create(['name' => 'Marta Ruiz']);
        $activa->tenants()->attach($tenant->id, ['joined_at' => now()]);
        $antigua = User::factory()->create(['name' => 'Pedro Gil']);
        $sinUso = User::factory()->create();
        actividadDe($activa, $tenant, cpuMs: 125_000, solicitudes: 1_340);
        actividadDe($antigua, null, cpuMs: 5_000, fecha: now(UsagePeriod::TIMEZONE)->subDays(20)->toDateString());

        Livewire::test(ServerPage::class)
            ->assertSee('Extractora El Roble')
            ->assertSee('2 min 5 s')
            ->assertSee('1.340')
            ->assertCanSeeTableRecords([$activa])
            ->assertCanNotSeeTableRecords([$antigua, $sinUso])
            ->set('period', '30')
            ->assertCanSeeTableRecords([$activa, $antigua])
            ->filterTable('tenant', $tenant->id)
            ->assertCanSeeTableRecords([$activa])
            ->assertCanNotSeeTableRecords([$antigua]);
    });

    it('deja de último a quien no tiene cifra al ordenar', function (): void {
        medirServidor([]);
        [$poco, $mucho, $soloArchivos] = User::factory()->count(3)->create();
        actividadDe($poco, null, 1_000);
        actividadDe($mucho, null, 9_000);
        StorageUsage::query()->insert(['id' => Str::uuid7(), 'user_id' => $soloArchivos->id, 'kind' => 'Equipos', 'bytes' => 10, 'files' => 1]);

        Livewire::test(ServerPage::class)
            ->assertCanSeeTableRecords([$mucho, $poco, $soloArchivos], inOrder: true)
            ->sortTable('cpu_ms')
            ->assertCanSeeTableRecords([$poco, $mucho, $soloArchivos], inOrder: true);
    });

    it('abre completa en el navegador', function (): void {
        medirServidor(['memory' => ['total' => 2 * GIGA, 'used' => GIGA]]);

        $this->get('/platform/servidor')->assertOk()->assertSee('Cómo ha venido el servidor');
    });

    it('no se abre a quien no es superadministrador', function (): void {
        $this->actingAs(User::factory()->create(['is_active' => true])->fresh())
            ->get('/platform/servidor')
            ->assertRedirect();
    });
});

it('escribe los tamaños y los tiempos como se leen', function (): void {
    expect(ServerUnits::bytes(12.2 * GIGA))->toBe('12 GB')
        ->and(ServerUnits::bytes(1.75 * GIGA))->toBe('1,8 GB')
        ->and(ServerUnits::bytes(340 * 1024 ** 2))->toBe('340 MB')
        ->and(ServerUnits::bytes(0))->toBe('0 B')
        ->and(ServerUnits::bytes(null))->toBe('—')
        ->and(ServerUnits::seconds(0.4))->toBe('menos de 1 s')
        ->and(ServerUnits::seconds(59.7))->toBe('1 min')
        ->and(ServerUnits::seconds(200))->toBe('3 min 20 s')
        ->and(ServerUnits::seconds(5400))->toBe('1 h 30 min');
});
