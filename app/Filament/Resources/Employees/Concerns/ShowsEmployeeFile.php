<?php

namespace App\Filament\Resources\Employees\Concerns;

use App\Domain\HumanResources\Enums\PayrollParameter;
use App\Domain\HumanResources\Services\PayrollParameterService;
use App\Domain\Reports\Services\FormatoHorasExtrasPdfService;
use App\Filament\Resources\Employees\Widgets\EmployeeMonthCalendar;
use App\Filament\Resources\Employees\Widgets\EmployeeProfileCard;
use App\Models\PayrollRun;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lo que tiene la ficha del trabajador, se pueda editar o solo consultar: las pestañas, la
 * tarjeta, el calendario y el formato de horas.
 */
trait ShowsEmployeeFile
{
    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return 'Información';
    }

    public function getContentTabIcon(): string|\BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedIdentification;
    }

    /** El nombre de la persona, no «Editar trabajador». */
    public function getHeading(): string|Htmlable
    {
        return $this->record->fullName();
    }

    /**
     * Arriba de las pestañas, la tarjeta de quién es y en qué está —contrato, carné,
     * salario, documentos— y el calendario del mes con sus horas y novedades. Reemplazan
     * la línea «cargo · documento · estado» que iba bajo el nombre.
     */
    protected function getHeaderWidgets(): array
    {
        return [EmployeeProfileCard::class, EmployeeMonthCalendar::class];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    /**
     * El formato de horas extras (TH-FOR-002) del trabajador, hecho con las horas del
     * reloj. Abre en la ventana de corte en curso; se puede pedir cualquier otra.
     */
    private function hoursFormAction(): Action
    {
        return Action::make('formatoHoras')
            ->label('Formato de horas')
            ->icon(Heroicon::OutlinedClock)
            ->color('gray')
            // Lleva el salario y la calculadora con valores: lo ve quien ve sueldos, como el
            // desprendible.
            ->authorize(fn (): bool => auth()->user()?->can('viewSalary', $this->record) ?? false)
            ->modalHeading('Formato de horas extras')
            ->modalDescription('Las horas de la portería en el formato TH-FOR-002, repartidas como las liquida la nómina, para que el jefe inmediato lo firme.')
            ->fillForm(function (): array {
                $cutoffDay = (int) app(PayrollParameterService::class)->valueOrDefault(
                    PayrollParameter::HoursCutoffDay,
                    plant_today()->toImmutable(),
                    $this->record->tenant_id,
                );
                [$from, $to] = PayrollRun::hoursWindowContaining(plant_today()->toImmutable(), $cutoffDay);

                return ['desde' => $from->toDateString(), 'hasta' => $to->toDateString()];
            })
            ->schema([
                DatePicker::make('desde')->label('Horas desde')->required(),
                DatePicker::make('hasta')->label('Horas hasta')->required()->afterOrEqual('desde'),
            ])
            ->modalSubmitActionLabel('Descargar PDF')
            ->action(function (array $data): StreamedResponse {
                $service = app(FormatoHorasExtrasPdfService::class);
                $to = CarbonImmutable::parse($data['hasta']);

                return response()->streamDownload(
                    fn () => print $service->generate($this->record, CarbonImmutable::parse($data['desde']), $to),
                    $service->filename($this->record, $to),
                );
            });
    }
}
