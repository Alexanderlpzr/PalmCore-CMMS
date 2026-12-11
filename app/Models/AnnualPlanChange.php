<?php

namespace App\Models;

use App\Domain\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una celda del plan que alguien cambió: qué decía y qué dice. */
#[Fillable([
    'tenant_id',
    'annual_plan_id',
    'annual_plan_correction_id',
    'user_id',
    'label',
    'month',
    'old_value',
    'new_value',
    'reason',
])]
class AnnualPlanChange extends BaseModel
{
    public function correction(): BelongsTo
    {
        return $this->belongsTo(AnnualPlanCorrection::class, 'annual_plan_correction_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'month' => 'integer',
            'old_value' => 'float',
            'new_value' => 'float',
        ];
    }
}
