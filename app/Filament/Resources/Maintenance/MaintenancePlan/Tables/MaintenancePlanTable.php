<?php

namespace App\Filament\Resources\Maintenance\MaintenancePlan\Tables;

use App\Domain\Maintenance\Enums\MaintenanceTimeFrequency;
use App\Domain\Maintenance\Enums\MaintenanceTriggerSource;
use App\Domain\Maintenance\Services\EquipmentMeterReadingService;
use App\Domain\Reports\Excel\TableExcelExport;
use App\Filament\Filters\PeriodFilter;
use App\Filament\Resources\Maintenance\MaintenancePlan\Actions\RegisterManualExecutionAction;
use App\Models\MaintenancePlan;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MaintenancePlanTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // La columna «Faltan» consulta el equipo de cada plan; sin esto sería
            // una consulta extra por fila.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['equipment', 'schedule', 'equipmentComponent']))
            ->columns([
                TextColumn::make('plan_number')
                    ->label('Nº Plan')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->weight('bold'),
                TextColumn::make('equipment.code')
                    ->label('Equipo')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Nombre')
                    ->description(fn (MaintenancePlan $record): ?string => $record->equipmentComponent ? 'Pieza: '.$record->equipmentComponent->name : null)
                    ->searchable()
                    ->limitWithTooltip(40),
                TextColumn::make('hours_remaining')
                    ->label('Faltan')
                    ->badge()
                    ->getStateUsing(fn (MaintenancePlan $record): ?string => app(EquipmentMeterReadingService::class)->remainingLabel($record))
                    ->color(fn (MaintenancePlan $record): string => app(EquipmentMeterReadingService::class)->remainingColor($record))
                    ->tooltip('Horas de horómetro que faltan para el vencimiento')
                    ->placeholder('—'),
                TextColumn::make('schedule.next_due_at')
                    ->label('Próx. vencimiento')
                    ->date('d/m/Y')
                    ->placeholder('Sin programar')
                    ->sortable(),
                TextColumn::make('time_frequency')
                    ->label('Frecuencia')
                    ->formatStateUsing(fn (?MaintenanceTimeFrequency $state): ?string => $state?->label())
                    ->placeholder('—')
                    ->sortable(),
                TextColumn::make('meter_interval')
                    ->numeric(maxDecimalPlaces: 4)
                    ->label('Horómetro')
                    ->alignEnd()
                    ->suffix(' h')
                    ->placeholder('—')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Activo')
                    ->boolean()
                    ->trueColor('success')
                    ->falseColor('gray'),
                // Disparador y Frecuencia describen cómo está configurado el plan,
                // no su estado: la píldora se reserva a «Faltan», que es la cuenta
                // atrás por la que se entra a esta pantalla.
                TextColumn::make('trigger_source')
                    ->label('Disparador')
                    ->formatStateUsing(fn (MaintenanceTriggerSource $state): string => $state->label())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('equipmentComponent.name')
                    ->label('Pieza')
                    ->placeholder('Todo el equipo')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('schedule.times_executed')
                    ->label('Ej.')
                    ->placeholder('0')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('responsibleUser.name')
                    ->label('Responsable')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Creado')
                    ->date('d/m/Y', plant_timezone())
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                TableExcelExport::action('Planes de mantenimiento'),
            ])
            // El período a la vista, encima de la tabla, como en talento humano.
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filters([
                PeriodFilter::make('created_at', 'Fecha de creación', timezone: plant_timezone()),
                // Los de las tarjetas de arriba.
                Filter::make('vencidos')
                    ->label('Vencidos')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('is_active', true)->whereHas('schedule', fn (Builder $q) => $q->where('next_due_at', '<', plant_clock()))),
                Filter::make('proximos')
                    ->label('Próximos 7 días')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('is_active', true)->whereHas('schedule', fn (Builder $q) => $q->whereBetween('next_due_at', [plant_clock(), plant_clock()->addDays(7)]))),
                SelectFilter::make('trigger_source')
                    ->label('Disparador')
                    ->options(MaintenanceTriggerSource::options()),
                SelectFilter::make('time_frequency')
                    ->label('Frecuencia')
                    ->options(MaintenanceTimeFrequency::options()),
                TernaryFilter::make('is_active')
                    ->label('Estado')
                    ->trueLabel('Activos')
                    ->falseLabel('Inactivos'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                RegisterManualExecutionAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
