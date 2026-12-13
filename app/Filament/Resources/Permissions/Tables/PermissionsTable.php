<?php

namespace App\Filament\Resources\Permissions\Tables;

use App\Support\Permissions\PermissionCatalog;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PermissionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                // Se busca por el nombre en español o por el código.
                TextColumn::make('name')
                    ->label('Permiso')
                    ->formatStateUsing(fn (string $state): string => PermissionCatalog::label($state))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(
                        fn (Builder $query): Builder => $query
                            ->whereIn('name', PermissionCatalog::search($search))
                            ->orWhere('name', 'ilike', '%'.$search.'%'),
                    )),
                TextColumn::make('area')
                    ->label('Área')
                    ->state(fn ($record): string => PermissionCatalog::area($record->name))
                    ->badge()
                    ->color('gray'),
                TextColumn::make('code')
                    ->label('Código')
                    ->state(fn ($record): string => $record->name)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('area')
                    ->label('Área')
                    ->options(PermissionCatalog::areaOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'])
                        ? $query->whereIn('name', array_keys(PermissionCatalog::areas()[$data['value']] ?? []))
                        : $query),
            ])
            ->recordActions([])
            ->toolbarActions([])
            ->defaultSort('name');
    }
}
