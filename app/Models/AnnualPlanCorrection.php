<?php

namespace App\Models;

use App\Domain\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una vez que se abrió el plan original aprobado para corregirlo: quién, por qué y si el
 * cambio va también a la reproyección. Mientras está abierta, quien la abrió puede editar.
 */
#[Fillable([
    'tenant_id',
    'annual_plan_id',
    'user_id',
    'reason',
    'mirrors_reprojection',
    'closed_at',
])]
class AnnualPlanCorrection extends BaseModel
{
    /** Una corrección que quedó abierta deja de valer al día siguiente. */
    public const HOURS_OPEN = 12;

    public function plan(): BelongsTo
    {
        return $this->belongsTo(AnnualPlan::class, 'annual_plan_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(AnnualPlanChange::class);
    }

    /** Solo abre el plan del que es, y solo a quien la abrió. */
    public function allows(AnnualPlan $plan, ?User $user): bool
    {
        return $this->closed_at === null
            && $this->annual_plan_id === $plan->id
            && $user !== null
            && $this->user_id === $user->id
            && $this->created_at->addHours(self::HOURS_OPEN)->isFuture();
    }

    protected function casts(): array
    {
        return [
            'mirrors_reprojection' => 'boolean',
            'closed_at' => 'datetime',
        ];
    }
}
