<?php

namespace App\Filament\Resources\PayrollRuns\Pages;

use App\Filament\Resources\PayrollRuns\PayrollRunResource;
use Filament\Resources\Pages\ViewRecord;

/** La nómina para consultarla: la que ya se cerró, o la de quien no la liquida. */
class ViewPayrollRun extends ViewRecord
{
    protected static string $resource = PayrollRunResource::class;
}
