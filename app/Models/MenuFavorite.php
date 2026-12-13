<?php

namespace App\Models;

use App\Domain\Shared\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una pantalla marcada con estrella en el menú: «screen» es su dirección dentro de la empresa. */
#[Fillable(['tenant_id', 'user_id', 'screen'])]
class MenuFavorite extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
