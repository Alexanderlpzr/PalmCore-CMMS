<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Filament\Pages\Certificados;
use App\Filament\Resources\Concerns\HasBackAction;
use App\Filament\Resources\Employees\Concerns\ShowsEmployeeFile;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Models\Employee;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * La ficha del trabajador para quien la consulta sin poder cambiarla. Portería ve la lista
 * del personal, pero no entra aquí.
 *
 * @property Employee $record
 */
class ViewEmployee extends ViewRecord
{
    use HasBackAction;
    use ShowsEmployeeFile;

    protected static string $resource = EmployeeResource::class;

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        abort_unless(EmployeeResource::can('viewFile', $this->getRecord()), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getBackAction(),
            $this->hoursFormAction(),
            Action::make('certificados')
                ->label('Certificados')
                ->icon(Heroicon::OutlinedDocumentCheck)
                ->color('gray')
                ->visible(fn (): bool => Certificados::canAccess())
                ->url(fn (): string => Certificados::getUrl()),
        ];
    }
}
