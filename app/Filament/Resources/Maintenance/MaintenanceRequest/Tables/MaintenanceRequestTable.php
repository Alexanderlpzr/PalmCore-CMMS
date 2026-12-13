<?php

namespace App\Filament\Resources\Maintenance\MaintenanceRequest\Tables;

use App\Domain\Maintenance\Enums\MaintenanceRequestPriority;
use App\Domain\Maintenance\Enums\MaintenanceRequestStatus;
use App\Domain\Maintenance\Enums\MaintenanceRequestType;
use App\Domain\Reports\Excel\TableExcelExport;
use App\Filament\Filters\PeriodFilter;
use App\Models\MaintenanceRequest;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MaintenanceRequestTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('request_number')
                    ->label('Número')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('equipment.code')
                    ->label('Equipo')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('title')
                    ->label('Título')
                    ->searchable()
                    ->limitWithTooltip(40),
                // Tipo es nominal; Prioridad es una escala y conserva el color.
                // La píldora se reserva a Estado, que es lo que se filtra a diario.
                TextColumn::make('request_type')
                    ->label('Tipo')
                    ->formatStateUsing(fn (MaintenanceRequestType $state): string => $state->label())
                    ->sortable(),
                TextColumn::make('priority')
                    ->label('Prioridad')
                    ->color(fn (MaintenanceRequestPriority $state): string => $state->color())
                    ->formatStateUsing(fn (MaintenanceRequestPriority $state): string => $state->label())
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (MaintenanceRequestStatus $state): string => $state->color())
                    ->formatStateUsing(fn (MaintenanceRequestStatus $state): string => $state->label())
                    ->sortable(),
                TextColumn::make('createdBy.name')
                    ->label('Creado por')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('requested_due_date')
                    ->label('Fecha límite')
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Creado')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                TableExcelExport::action('Solicitudes de mantenimiento'),
            ])
            // El período a la vista, encima de la tabla, como en talento humano.
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filters([
                PeriodFilter::make('created_at', 'Fecha de solicitud', timezone: plant_timezone()),
                // Los de las tarjetas de arriba.
                Filter::make('por_revisar')
                    ->label('Por revisar')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereIn('status', [MaintenanceRequestStatus::Submitted->value, MaintenanceRequestStatus::UnderReview->value])),
                Filter::make('aprobadas_sin_ot')
                    ->label('Aprobadas sin OT')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('status', MaintenanceRequestStatus::Approved->value)->whereNull('work_order_id')),
                SelectFilter::make('request_type')
                    ->label('Tipo')
                    ->options(MaintenanceRequestType::options()),
                SelectFilter::make('priority')
                    ->label('Prioridad')
                    ->options(MaintenanceRequestPriority::options()),
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(MaintenanceRequestStatus::options()),
            ])
            ->recordActions([
                ViewAction::make()
                    ->tooltip('Ver el detalle de esta solicitud'),
                EditAction::make()
                    ->tooltip('Editar los datos de esta solicitud')
                    ->visible(fn (MaintenanceRequest $record): bool => $record->isEditable()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
