<?php

namespace App\Filament\Resources\Roles;

use App\Filament\Concerns\OnlyForSuperAdmins;
use App\Filament\Resources\Roles\Pages\CreateRole;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Roles\Schemas\RoleForm;
use App\Filament\Resources\Roles\Tables\RolesTable;
use App\Models\Role;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class RoleResource extends Resource
{
    use OnlyForSuperAdmins;

    protected static ?string $model = Role::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $modelLabel = 'rol';

    protected static ?string $pluralModelLabel = 'Roles';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|UnitEnum|null $navigationGroup = 'Administración';

    protected static ?int $navigationSort = 2;

    protected static bool $isScopedToTenant = false;

    public static function hasRecordTitle(): bool
    {
        return true;
    }

    /** «Editar Almacén», no «Editar rol»: con doce roles hay que saber cuál se tiene abierto. */
    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record instanceof Role ? Role::humanizeName($record->name) : parent::getRecordTitle($record);
    }

    public static function form(Schema $schema): Schema
    {
        return RoleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RolesTable::configure($table);
    }

    /** Solo los roles de la empresa en la que se está: cada una tiene los suyos. */
    public static function getEloquentQuery(): Builder
    {
        $tenantId = Filament::getTenant()?->id;
        setPermissionsTeamId($tenantId);

        return parent::getEloquentQuery()->where('team_id', $tenantId);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }
}
