<?php

use App\Domain\Platform\Enums\HealthStatus;
use App\Domain\Platform\Services\HealthWatchService;
use App\Domain\Platform\Services\SystemHealthService;
use App\Filament\Platform\Pages\BackupsPage;
use App\Livewire\Notifications\Campana;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Backup\Events\BackupHasFailed;

/*
 * Una copia de seguridad que falla avisa por la campana del superadministrador, y la de
 * Cloudflare se vigila aparte de la del servidor (2026-12-12).
 */

beforeEach(function (): void {
    $this->superAdmin = User::factory()->create(['is_super_admin' => true, 'is_active' => true]);
    Cache::put('platform.scheduler.heartbeat', now()->toISOString());
    Cache::forget('platform.health.last_notified_state');
});

/** Deja en cada destino una copia con la antigüedad pedida, en horas. */
function copiasHaceHoras(array $horasPorDisco): void
{
    config(['backup.backup.destination.disks' => array_keys($horasPorDisco)]);

    foreach ($horasPorDisco as $disco => $horas) {
        Storage::fake($disco);
        $ruta = config('backup.backup.name').'/copia.zip';
        Storage::disk($disco)->put($ruta, 'zip');
        touch(Storage::disk($disco)->path($ruta), now()->subHours($horas)->timestamp);
    }
}

function chequeoDeRespaldos(): array
{
    return collect(app(SystemHealthService::class)->checks())->firstWhere('key', 'backups');
}

it('tells the super admin in the bell, once, that a backup failed and where', function (): void {
    $otro = User::factory()->create(['is_super_admin' => false, 'is_active' => true]);

    // Aquí «r2» no está configurado, así que consultarlo revienta: igual que en producción
    // con Cloudflare caído. El aviso tiene que salir de todos modos.
    event(new BackupHasFailed(new RuntimeException('Connection timed out'), 'r2', 'pajuil-cmms'));

    $aviso = $this->superAdmin->notifications()->sole();

    expect($aviso->data['title'])->toBe('Falló la copia de seguridad')
        ->and($aviso->data['body'])->toContain('«Cloudflare»')->toContain('Connection timed out')
        ->and($aviso->data['status'])->toBe('danger')
        ->and($aviso->data['url'])->toBe(BackupsPage::getUrl(panel: 'platform'))
        ->and($otro->notifications()->count())->toBe(0);
});

it('shows those warnings in the bell of the platform panel, in red when critical', function (): void {
    copiasHaceHoras(['local' => 2, 'r2' => 80]);
    app(HealthWatchService::class)->run();

    $aviso = $this->superAdmin->notifications()->sole();
    expect($aviso->data['status'])->toBe('danger')
        ->and($aviso->data['body'])->toContain('Cloudflare: hace 80 h');

    $panel = Filament::getPanel('platform');
    Filament::setCurrentPanel($panel);
    $this->actingAs($this->superAdmin);

    expect($panel->getDatabaseNotificationsLivewireComponent())->toBe(Campana::class);
    Livewire::test(Campana::class)->assertOk()->assertSee('Cloudflare: hace 80 h');
});

it('does not call the backups healthy while one destination is missing its copy', function (array $horas, HealthStatus $estado): void {
    copiasHaceHoras($horas);

    expect(chequeoDeRespaldos()['status'])->toBe($estado);
})->with([
    'al día en los dos' => [['local' => 2, 'r2' => 2], HealthStatus::Ok],
    'Cloudflare sin la de anoche' => [['local' => 2, 'r2' => 40], HealthStatus::Warning],
    'Cloudflare hace días' => [['local' => 2, 'r2' => 80], HealthStatus::Critical],
    'el servidor hace días' => [['local' => 80, 'r2' => 2], HealthStatus::Critical],
]);

it('says it does not know when a destination cannot be read', function (): void {
    copiasHaceHoras(['local' => 2]);
    config(['backup.backup.destination.disks' => ['local', 'disco-inexistente']]);

    expect(chequeoDeRespaldos()['status'])->toBe(HealthStatus::Unknown);
});

it('shows each destination on the backups page', function (): void {
    copiasHaceHoras(['local' => 2, 'r2' => 80]);
    Filament::setCurrentPanel(Filament::getPanel('platform'));
    $this->actingAs($this->superAdmin);

    Livewire::test(BackupsPage::class)
        ->assertOk()
        ->assertSeeInOrder(['Servidor', 'hace 2 h', 'Cloudflare', 'hace 80 h'])
        ->assertDontSee('no de perder la máquina');
});

it('still keeps the copy on the server when Cloudflare is down, and names the one that failed', function (): void {
    Storage::fake('local');
    $carpeta = sys_get_temp_dir().'/respaldo-'.uniqid();
    mkdir($carpeta);
    file_put_contents($carpeta.'/foto.txt', 'x');

    config([
        'backup.backup.destination.disks' => ['r2', 'local'],
        'backup.backup.source.files.include' => [$carpeta],
        // Un puerto cerrado de esta misma máquina: se cae al instante y sin salir a internet.
        'filesystems.disks.r2' => [...config('filesystems.disks.r2'), 'key' => 'x', 'secret' => 'x', 'bucket' => 'x', 'endpoint' => 'http://127.0.0.1:1', 'retries' => 0],
    ]);

    $this->artisan('backup:run', ['--only-files' => true])->assertSuccessful();

    expect(Storage::disk('local')->files(config('backup.backup.name')))->toHaveCount(1)
        ->and($this->superAdmin->notifications()->sole()->data['body'])->toContain('«Cloudflare»');
});
