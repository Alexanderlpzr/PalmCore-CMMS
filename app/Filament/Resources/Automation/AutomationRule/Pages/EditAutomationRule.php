<?php

namespace App\Filament\Resources\Automation\AutomationRule\Pages;

use App\Filament\Resources\Automation\AutomationRule\AutomationRuleResource;
use Filament\Resources\Pages\EditRecord;

class EditAutomationRule extends EditRecord
{
    protected static string $resource = AutomationRuleResource::class;

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Automatización actualizada';
    }
}
