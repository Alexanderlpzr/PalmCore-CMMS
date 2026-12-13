<?php

use App\Console\Commands\NotifyCommercialCommand;
use App\Console\Commands\NotifyOverdueSstFindingsCommand;
use App\Console\Commands\SendOverdueMaintenanceNotificationsCommand;
use App\Domain\Platform\Services\BackupService;
use App\Domain\Platform\Services\PlatformSettingsService;
use App\Domain\Reports\Services\ReportManager;
use App\Jobs\DetectStaleMeterReadingsJob;
use App\Jobs\EvaluateAutomationRulesJob;
use App\Jobs\GeneratePreventiveWorkOrdersJob;
use App\Jobs\MeasureServerUsageJob;
use App\Jobs\PresumeAdministrativeWorkdaysJob;
use App\Jobs\RecalculateAllEquipmentKpisJob;
use App\Jobs\SnapshotPlantKpisJob;
use App\Jobs\WatchPlatformHealthJob;
use App\Models\Tenant;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * El latido del scheduler.
 *
 * Si el scheduler deja de correr, nada falla: los preventivos simplemente no se
 * generan, el mes no se cierra y las alertas no se levantan. No hay error, no hay log
 * y nadie se entera hasta que una máquina se rompe. Este latido es lo que le permite
 * al panel de plataforma afirmar que el reloj del sistema sigue andando —y, sobre
 * todo, gritar cuando se para.
 */
Schedule::call(fn () => Cache::forever('platform.scheduler.heartbeat', now()->toISOString()))
    ->name('platform:heartbeat')
    ->everyFiveMinutes();

// El vigilante: revisa la salud cada hora y avisa al superadministrador solo cuando
// algo cambia a mal (o vuelve a estar bien). Un panel que hay que abrir para enterarse
// no sirve de nada un viernes por la noche.
Schedule::job(new WatchPlatformHealthJob)
    ->hourly()
    ->onOneServer();

// Disco, memoria y procesador, para la página «Servidor». Dos minutos después del cuarto
// de hora: el programa que mide desde afuera (deploy/scripts/medir-servidor.sh) corre en
// punto, y así se lee su informe recién hecho y no el anterior.
Schedule::job(new MeasureServerUsageJob)
    ->cron('2-59/15 * * * *')
    ->onOneServer();

Schedule::job(new RecalculateAllEquipmentKpisJob)
    ->dailyAt('02:00')
    ->onOneServer();

Schedule::call(fn () => ReportManager::cleanupOldReports())
    ->name('reports:cleanup')
    ->dailyAt('03:00')
    ->onOneServer();

Schedule::command(SendOverdueMaintenanceNotificationsCommand::class)
    ->dailyAt('08:00')
    ->onOneServer();

// Los hallazgos de SST que se vencieron sin corregirse: un aviso por hallazgo.
Schedule::command(NotifyOverdueSstFindingsCommand::class)
    ->dailyAt('07:00')
    ->onOneServer();

// Lo comercial: cartera vencida, cargues sin facturar, ofertas por cumplirse y tanques
// sin medir o con acidez alta. Un aviso por tema, solo con lo nuevo.
Schedule::command(NotifyCommercialCommand::class)
    ->dailyAt('07:15')
    ->onOneServer();

// Dispatch one EvaluateAutomationRulesJob per active tenant every hour.
// ShouldBeUnique on the job prevents concurrent evaluation per tenant.
Schedule::call(function (): void {
    Tenant::withoutGlobalScopes()
        ->where('is_active', true)
        ->select('id')
        ->each(fn (Tenant $tenant) => EvaluateAutomationRulesJob::dispatch($tenant->id));
})
    ->name('automations:evaluate')
    ->hourly()
    ->onOneServer();

// A7 — los horómetros mudos, antes de generar los preventivos: un plan por horas
// que no recibe lecturas deja de generar OTs en silencio, y el silencio es el
// problema. Se avisa la misma mañana, no el día que la máquina se rompe.
Schedule::call(function (): void {
    Tenant::withoutGlobalScopes()
        ->where('is_active', true)
        ->select('id')
        ->each(fn (Tenant $tenant) => DetectStaleMeterReadingsJob::dispatch($tenant->id));
})
    ->name('maintenance:detect-stale-meters')
    ->dailyAt('04:30')
    ->onOneServer();

// Generate the preventive work orders due in the next 7 days, one job per tenant.
// The generator skips plans that already have an open OT, so this is safe to
// re-run; it is what turns the maintenance plans into actual work.
Schedule::call(function (): void {
    Tenant::withoutGlobalScopes()
        ->where('is_active', true)
        ->select('id')
        ->each(fn (Tenant $tenant) => GeneratePreventiveWorkOrdersJob::dispatch($tenant->id));
})
    ->name('maintenance:generate-preventives')
    ->dailyAt('05:00')
    ->onOneServer();

// La jornada presunta de los administrativos que ayer no marcaron en portería, pasada
// la medianoche de la planta: el día ya terminó y nadie va a marcar en él.
Schedule::call(function (): void {
    Tenant::withoutGlobalScopes()
        ->where('is_active', true)
        ->select('id')
        ->each(fn (Tenant $tenant) => PresumeAdministrativeWorkdaysJob::dispatch($tenant->id));
})
    ->name('attendance:presume-workdays')
    ->dailyAt('00:30')
    ->timezone('America/Bogota')
    ->onOneServer();

// Cierra el mes en curso y el anterior, cada día. A diario y no el día 1: el
// calendario de producción se termina de llenar después de que el mes acaba y los
// paros se registran tarde, así que un cierre único congelaba las cifras de antes
// de los últimos apuntes y nada volvía a mirarlas.
Schedule::job(new SnapshotPlantKpisJob)
    ->dailyAt('04:00')
    ->onOneServer();

// Horizon metrics snapshots — required for dashboard graphs to populate
Schedule::command('horizon:snapshot')
    ->everyFiveMinutes();

// Respaldo diario de la base a la 1:00, limpieza a la 1:30.
//
// El interruptor vive en la base de datos y lo controla el superadministrador desde el
// panel: hay etapas —una instalación recién montada, una migración en curso— en las que
// respaldar cada noche no aporta nada. Apagarlo es una decisión legítima, y por eso
// queda registrada con autor y fecha; lo que no es legítimo es que el sistema deje de
// respaldar sin que nadie lo haya decidido, que es como estuvo hasta hoy.
$automaticBackupsEnabled = fn (): bool => app(PlatformSettingsService::class)->automaticBackupsEnabled();

Schedule::command('backup:run --only-db')
    ->dailyAt('01:00')
    ->onOneServer()
    ->runInBackground()
    ->when($automaticBackupsEnabled);

// Una vez por semana, el respaldo completo: la base y los archivos que suben los
// usuarios (fotos, documentos, adjuntos, firmas), que el diario no trae.
$fullBackup = 'backup:run --filename-suffix='.BackupService::FULL_SUFFIX;

Schedule::command($fullBackup)
    ->weeklyOn(0, '02:00')
    ->onOneServer()
    ->runInBackground()
    ->when($automaticBackupsEnabled);

// El segundo intento, solo si en algún destino falta la copia. Un despliegue a la misma
// hora corta la copia sin dejar error, y la completa no volvía a salir hasta la otra semana.
Schedule::command('backup:run --only-db')
    ->dailyAt('03:00')
    ->onOneServer()
    ->runInBackground()
    ->when($automaticBackupsEnabled)
    ->when(fn (): bool => app(BackupService::class)->isMissing(12));

Schedule::command($fullBackup)
    ->dailyAt('04:30')
    ->onOneServer()
    ->runInBackground()
    ->when($automaticBackupsEnabled)
    ->when(fn (): bool => app(BackupService::class)->isMissing(7 * 24, full: true));

Schedule::command('backup:clean')
    ->dailyAt('01:30')
    ->onOneServer()
    ->when($automaticBackupsEnabled);
