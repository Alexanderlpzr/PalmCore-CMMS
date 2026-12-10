<?php

namespace App\Filament\Concerns;

use App\Domain\Commercial\Services\MonthlyManagementReport;
use App\Domain\Reports\Excel\ManagementReportExcel;
use App\Domain\Reports\Services\ManagementReportPdfService;
use App\Models\Tenant;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * El botón «Informe de gerencia» (PDF o Excel) de una página con `$year`: el cuadro cruce
 * de la Directora y el tablero de Dirección del gerente bajan el mismo informe.
 */
trait DownloadsManagementReport
{
    protected function managementReportActions(): ActionGroup
    {
        return ActionGroup::make([
            $this->managementReportAction('informePdf', 'En PDF', Heroicon::OutlinedDocumentText, function (Tenant $tenant, int $month): StreamedResponse {
                $service = app(ManagementReportPdfService::class);
                $bytes = $service->generate($tenant, (int) $this->year, $month);

                return response()->streamDownload(fn () => print ($bytes), $service->filename((int) $this->year, $month), ['Content-Type' => 'application/pdf']);
            }),
            $this->managementReportAction('informeExcel', 'En Excel', Heroicon::OutlinedTableCells, fn (Tenant $tenant, int $month): StreamedResponse => app(ManagementReportExcel::class)->download($tenant, (int) $this->year, $month)),
        ])
            ->label('Informe de gerencia')
            ->icon(Heroicon::OutlinedPresentationChartLine)
            ->button()
            ->color('primary');
    }

    /** El mes que el informe propone: el último con despachos del año que se mira. */
    protected function managementReportMonth(): int
    {
        $latest = app(MonthlyManagementReport::class)->latestMonth((string) filament()->getTenant()->getKey());

        return $latest->year === (int) $this->year ? $latest->month : 12;
    }

    /**
     * El informe de un mes del año que se mira: el mes y lo acumulado del año hasta él.
     *
     * @param  callable(Tenant, int): StreamedResponse  $download
     */
    private function managementReportAction(string $name, string $label, Heroicon $icon, callable $download): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->modalHeading(fn (): string => "Informe de gerencia {$this->year}")
            ->modalDescription('El mes elegido y lo acumulado del año hasta ese mes: aceite y palmiste por cliente, facturación, cartera, fruta por proveedor, planta y ofertas abiertas.')
            ->modalSubmitActionLabel('Descargar')
            ->schema([
                Select::make('month')
                    ->label('Mes')
                    ->options(MonthlyManagementReport::MONTHS)
                    ->default(fn (): int => $this->managementReportMonth())
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(fn (array $data): StreamedResponse => $download(filament()->getTenant(), (int) $data['month']));
    }
}
