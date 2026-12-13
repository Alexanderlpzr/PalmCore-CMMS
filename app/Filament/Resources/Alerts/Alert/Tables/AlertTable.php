<?php

namespace App\Filament\Resources\Alerts\Alert\Tables;

use App\Domain\Alerts\Enums\AlertCategory;
use App\Domain\Alerts\Enums\AlertSeverity;
use App\Domain\Alerts\Enums\AlertStatus;
use App\Domain\Reports\Excel\TableExcelExport;
use App\Filament\Filters\PeriodFilter;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AlertTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('severity')
                    ->label('Criticidad')
                    ->badge()
                    ->sortable()
                    ->placeholder('Desconocido')
                    ->color(fn (?AlertSeverity $state): string => $state?->color() ?? 'gray')
                    ->formatStateUsing(fn (?AlertSeverity $state): ?string => $state?->label()),

                // Categoría es nominal (de qué trata la alerta), no una escala: el
                // color se reserva para Criticidad y Estado, que son los que se
                // escanean para decidir qué atender primero.
                TextColumn::make('category')
                    ->label('Categoría')
                    ->placeholder('Desconocida')
                    ->formatStateUsing(fn (?AlertCategory $state): ?string => $state?->label()),

                TextColumn::make('title')
                    ->label('Alerta')
                    ->searchable()
                    ->wrap()
                    ->weight('semibold'),

                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->sortable()
                    ->placeholder('Desconocido')
                    ->color(fn (?AlertStatus $state): string => $state?->color() ?? 'gray')
                    ->formatStateUsing(fn (?AlertStatus $state): ?string => $state?->label()),

                TextColumn::make('closedBy.name')
                    ->label('Cerrada por')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('closed_at')
                    ->label('Cerrada')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Creada')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->headerActions([
                TableExcelExport::action('Alertas'),
            ])
            // El período a la vista, encima de la tabla, como en talento humano.
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filters([
                PeriodFilter::make('created_at', 'Fecha de la alerta', timezone: plant_timezone()),
                SelectFilter::make('severity')
                    ->label('Criticidad')
                    ->options(AlertSeverity::options())
                    ->attribute('severity'),

                SelectFilter::make('category')
                    ->label('Categoría')
                    ->options(AlertCategory::options())
                    ->attribute('category'),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(AlertStatus::options())
                    ->attribute('status')
                    ->default(AlertStatus::Open->value),
            ])
            ->actions([
                ViewAction::make(),
            ])
            ->striped();
    }
}
