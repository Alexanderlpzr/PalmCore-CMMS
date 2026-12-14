<?php

namespace App\Filament\Resources\Maintenance\WorkOrder;

use App\Filament\Resources\Maintenance\WorkOrder\Pages\CreateWorkOrder;
use App\Filament\Resources\Maintenance\WorkOrder\Pages\EditWorkOrder;
use App\Filament\Resources\Maintenance\WorkOrder\Pages\ListWorkOrders;
use App\Filament\Resources\Maintenance\WorkOrder\Pages\ViewWorkOrder;
use App\Filament\Resources\Maintenance\WorkOrder\RelationManagers\AttachmentsRelationManager;
use App\Filament\Resources\Maintenance\WorkOrder\RelationManagers\CommentsRelationManager;
use App\Filament\Resources\Maintenance\WorkOrder\RelationManagers\PartsRelationManager;
use App\Filament\Resources\Maintenance\WorkOrder\RelationManagers\TasksRelationManager;
use App\Filament\Resources\Maintenance\WorkOrder\Schemas\WorkOrderForm;
use App\Filament\Resources\Maintenance\WorkOrder\Schemas\WorkOrderInfolist;
use App\Filament\Resources\Maintenance\WorkOrder\Tables\WorkOrderTable;
use App\Models\WorkOrder;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class WorkOrderResource extends Resource
{
    protected static ?string $model = WorkOrder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $modelLabel = 'orden de trabajo';

    protected static ?string $pluralModelLabel = 'Órdenes de trabajo';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|UnitEnum|null $navigationGroup = 'Mantenimiento';

    protected static ?int $navigationSort = 3;

    protected static bool $isScopedToTenant = true;

    public static function form(Schema $schema): Schema
    {
        return WorkOrderForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return WorkOrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return WorkOrderTable::configure($table);
    }

    public static function getRelations(): array
    {
        // El flujo se colapsó a «crear y cerrar» (como el Excel del cliente): se
        // dejan solo las pestañas que aportan a ese registro. Técnicos, Contratistas,
        // Permisos de trabajo, Registro de Tiempo y Firmas de Conformidad se retiran
        // (sus relation managers quedan en disco, dormidos).
        return [
            // El checklist del preventivo, solo en las OT que traen tareas del plan.
            'tasks' => TasksRelationManager::class,
            'parts' => PartsRelationManager::class,
            'comments' => CommentsRelationManager::class,
            'attachments' => AttachmentsRelationManager::class,
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['equipment']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWorkOrders::route('/'),
            'create' => CreateWorkOrder::route('/create'),
            'view' => ViewWorkOrder::route('/{record}'),
            'edit' => EditWorkOrder::route('/{record}/edit'),
        ];
    }
}
