<?php

namespace App\Support;

use App\Filament\Pages\Alimentacion;
use App\Filament\Pages\Certificados;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Despachos;
use App\Filament\Pages\Energia;
use App\Filament\Pages\Kardex;
use App\Filament\Pages\Porteria;
use App\Filament\Pages\RevisarHoras;
use App\Filament\Pages\TanquesAceite;
use App\Filament\Resources\AttendanceDays\AttendanceDayResource;
use App\Filament\Resources\AttendanceScans\AttendanceScanResource;
use App\Filament\Resources\Audit\AuditLogResource;
use App\Filament\Resources\Commercial\KernelInventoryCount\KernelInventoryCountResource;
use App\Filament\Resources\Commercial\KernelTollLoad\KernelTollLoadResource;
use App\Filament\Resources\Downtime\DowntimeEventResource;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Inventory\SparePart\SparePartResource;
use App\Filament\Resources\Maintenance\IssueReport\IssueReportResource;
use App\Filament\Resources\Maintenance\MaintenancePlan\MaintenancePlanResource;
use App\Filament\Resources\Maintenance\WorkOrder\WorkOrderResource;
use App\Filament\Resources\MeterReadings\MeterReadingResource;
use App\Filament\Resources\PayrollRuns\PayrollRunResource;
use App\Filament\Resources\ProductionCalendar\ProductionCalendarResource;
use App\Filament\Resources\Safety\SstFindingResource;

/**
 * Las palabras con que la gente busca una pantalla en el menú, además de su nombre y su módulo
 * (2026-12-14): quien escribe «paros» u «OT» encuentra lo que el menú llama de otra manera.
 */
class MenuSearch
{
    /** @var array<class-string, string> */
    private const array KEYWORDS = [
        IssueReportResource::class => 'daños fallas averías',
        WorkOrderResource::class => 'ot ots trabajos',
        MaintenancePlanResource::class => 'preventivos',
        DowntimeEventResource::class => 'paros detenciones',
        MeterReadingResource::class => 'lecturas horas trabajadas',
        Energia::class => 'luz kwh contador',
        SparePartResource::class => 'materiales existencias stock',
        Despachos::class => 'vale salida',
        Kardex::class => 'movimientos entradas salidas',
        ProductionCalendarResource::class => 'fruta procesada toneladas rff',
        TanquesAceite::class => 'cpo medidas',
        KernelInventoryCountResource::class => 'pko almendra',
        KernelTollLoadResource::class => 'pko',
        AttendanceDayResource::class => 'asistencia',
        RevisarHoras::class => 'horas asistencia',
        AttendanceScanResource::class => 'entradas salidas carné qr',
        Porteria::class => 'entradas salidas carné qr',
        Alimentacion::class => 'comidas almuerzos',
        PayrollRunResource::class => 'pagos quincena sueldos',
        EmployeeResource::class => 'trabajadores empleados carnés',
        Certificados::class => 'certificación laboral carta retiro',
        SstFindingResource::class => 'seguridad ambiental',
        Dashboard::class => 'kpi indicadores',
        AuditLogResource::class => 'auditoría',
    ];

    /**
     * Solo de las pantallas que la persona tiene en su menú.
     *
     * @return array<string, string> Nombre en el menú => palabras
     */
    public static function keywords(): array
    {
        $keywords = [];

        foreach (self::KEYWORDS as $screen => $words) {
            if ($screen::shouldRegisterNavigation() && $screen::canAccess()) {
                $keywords[$screen::getNavigationLabel()] = $words;
            }
        }

        return $keywords;
    }
}
