<?php

namespace App\Filament\Resources\Automation\AutomationRule;

use App\Filament\Concerns\OnlyForSuperAdmins;
use App\Filament\Resources\Automation\AutomationRule\Pages\EditAutomationRule;
use App\Filament\Resources\Automation\AutomationRule\Pages\ListAutomationRules;
use App\Filament\Resources\Automation\AutomationRule\Schemas\AutomationRuleForm;
use App\Filament\Resources\Automation\AutomationRule\Tables\AutomationRuleTable;
use App\Models\AutomationRule;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class AutomationRuleResource extends Resource
{
    use OnlyForSuperAdmins;

    protected static ?string $model = AutomationRule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?string $modelLabel = 'automatización';

    protected static ?string $pluralModelLabel = 'Automatizaciones';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|UnitEnum|null $navigationGroup = 'Administración';

    protected static ?int $navigationSort = 4;

    protected static bool $isScopedToTenant = true;

    public static function form(Schema $schema): Schema
    {
        return AutomationRuleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AutomationRuleTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAutomationRules::route('/'),
            'edit' => EditAutomationRule::route('/{record}/edit'),
        ];
    }
}
