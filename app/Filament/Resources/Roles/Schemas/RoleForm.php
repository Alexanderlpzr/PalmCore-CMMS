<?php

namespace App\Filament\Resources\Roles\Schemas;

use App\Models\Permission;
use App\Support\Permissions\PermissionCatalog;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;

class RoleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Rol')
                    ->schema([
                        TextInput::make('name')
                            ->label('Nombre del rol')
                            ->required()
                            ->maxLength(100)
                            // Cada empresa tiene sus roles con los mismos nombres.
                            ->unique(
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('team_id', Filament::getTenant()?->getKey()),
                            ),
                    ]),

                ...self::permissionSections(),
            ]);
    }

    /**
     * Una lista de permisos por área, cada una dueña solo de los suyos: guardar una no toca
     * las demás. «Otros» recoge los que estén en la base y no en el catálogo, para que no
     * queden asignados sin que nadie los vea.
     *
     * @return list<Section>
     */
    private static function permissionSections(): array
    {
        $ids = Permission::query()->where('guard_name', 'web')->orderBy('name')->pluck('id', 'name');
        $uncatalogued = $ids->keys()->diff(array_keys(PermissionCatalog::labels()));

        $areas = [
            ...PermissionCatalog::areas(),
            PermissionCatalog::OTHER => $uncatalogued->combine($uncatalogued)->all(),
        ];

        $sections = [];

        foreach ($areas as $area => $labels) {
            $options = collect($labels)
                ->filter(fn (string $label, string $name): bool => $ids->has($name))
                ->mapWithKeys(fn (string $label, string $name): array => [$ids[$name] => $label])
                ->all();

            if ($options === []) {
                continue;
            }

            $sections[] = Section::make($area)
                ->description(match ($area) {
                    PermissionCatalog::FRONDA => 'Esas pantallas solo abren para el superadministrador, aunque el rol tenga el permiso.',
                    PermissionCatalog::WITHOUT_EFFECT => 'Ninguna pantalla los consulta: marcarlos o quitarlos no cambia nada.',
                    default => null,
                })
                ->collapsible()
                ->collapsed(in_array($area, [PermissionCatalog::FRONDA, PermissionCatalog::WITHOUT_EFFECT], true))
                ->schema([
                    CheckboxList::make('permissions_'.Str::slug($area, '_'))
                        ->label('Permisos de '.$area)
                        ->hiddenLabel()
                        ->relationship(
                            'permissions',
                            'name',
                            fn (Builder $query): Builder => $query->whereIn($query->qualifyColumn('name'), array_keys($labels)),
                        )
                        ->options($options)
                        ->bulkToggleable(count($options) > 1)
                        ->columns(['default' => 1, 'md' => 2, 'xl' => 3]),
                ]);
        }

        return $sections;
    }
}
