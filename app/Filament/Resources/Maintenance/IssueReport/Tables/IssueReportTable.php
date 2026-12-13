<?php

namespace App\Filament\Resources\Maintenance\IssueReport\Tables;

use App\Domain\Assets\Enums\IssueSeverity;
use App\Domain\Maintenance\Enums\IssueReportStatus;
use App\Domain\Reports\Excel\TableExcelExport;
use App\Filament\Filters\PeriodFilter;
use App\Models\EquipmentIssueReport;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class IssueReportTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('equipment.code')
                    ->label('Equipo')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('equipment.name')
                    ->label('Nombre del equipo')
                    ->searchable()
                    ->limitWithTooltip(30),
                TextColumn::make('severity')
                    ->label('Criticidad')
                    ->badge()
                    ->color(fn (IssueSeverity $state): string => $state->color())
                    ->formatStateUsing(fn (IssueSeverity $state): string => $state->label())
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (IssueReportStatus $state): string => $state->color())
                    ->formatStateUsing(fn (IssueReportStatus $state): string => $state->label())
                    ->sortable(),
                TextColumn::make('reporter_name')
                    ->label('Reportado por')
                    ->placeholder('Anónimo')
                    ->searchable(),
                TextColumn::make('description')
                    ->label('Descripción')
                    ->limitWithTooltip(60)
                    ->wrap(),
                TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->headerActions([
                TableExcelExport::action('Reportes de novedad'),
            ])
            // El período a la vista, encima de la tabla, como en talento humano.
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filters([
                PeriodFilter::make('created_at', 'Fecha del reporte', timezone: plant_timezone()),
                SelectFilter::make('severity')
                    ->label('Criticidad')
                    ->options(IssueSeverity::options()),
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(IssueReportStatus::options()),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->tooltip('Ver el detalle del reporte'),
                DeleteAction::make()
                    ->label('Eliminar')
                    ->tooltip('Eliminar este reporte de novedad')
                    ->modalHeading('Eliminar reporte')
                    ->modalDescription('El reporte dejará de aparecer en el listado. Puedes recuperarlo luego con el filtro "Papelera".')
                    ->visible(fn (EquipmentIssueReport $record): bool => $record->status !== IssueReportStatus::Open),
                RestoreAction::make()
                    ->label('Restaurar')
                    ->tooltip('Recuperar este reporte eliminado'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->label('Eliminar seleccionados'),
                    RestoreBulkAction::make()->label('Restaurar seleccionados'),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
