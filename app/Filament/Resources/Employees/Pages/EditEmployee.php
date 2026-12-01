<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Filament\Pages\Certificados;
use App\Filament\Resources\Concerns\HasBackAction;
use App\Filament\Resources\Employees\Concerns\ShowsEmployeeFile;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Models\Employee;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

/**
 * La ficha del trabajador, en pestañas: «Información» y a su lado «Documentos»,
 * novedades, bonificaciones y descuentos.
 *
 * Antes el formulario iba arriba y las tablas relacionadas apiladas debajo, así que para
 * llegar a la carpeta de alguien había que desplazarse por toda su ficha. Combinar el
 * formulario con las pestañas de las relaciones deja cada cosa a un clic.
 *
 * @property Employee $record
 */
class EditEmployee extends EditRecord
{
    use HasBackAction;
    use ShowsEmployeeFile;

    protected static string $resource = EmployeeResource::class;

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
                ->url(fn (): string => Certificados::getUrl(['trabajador' => $this->record->getKey()])),
            DeleteAction::make(),
        ];
    }
}
