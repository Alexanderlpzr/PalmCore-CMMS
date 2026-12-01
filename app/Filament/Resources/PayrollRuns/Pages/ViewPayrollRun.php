<?php

namespace App\Filament\Resources\PayrollRuns\Pages;

use App\Filament\Resources\Concerns\HasBackAction;
use App\Filament\Resources\PayrollRuns\PayrollRunResource;
use Filament\Resources\Pages\ViewRecord;

/** La nómina para consultarla: la que ya se cerró, o la de quien no la liquida. */
class ViewPayrollRun extends ViewRecord
{
    use HasBackAction;

    protected static string $resource = PayrollRunResource::class;

    protected function getHeaderActions(): array
    {
        return [$this->getBackAction()];
    }
}
