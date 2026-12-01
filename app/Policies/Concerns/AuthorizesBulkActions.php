<?php

namespace App\Policies\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Los permisos para borrar y restaurar varios a la vez.
 *
 * Filament deja pasar lo que la política no contesta: sin `deleteAny`, cualquiera que viera
 * una lista podía borrarla en lote aunque no pudiera borrar uno solo. Portería borraba
 * trabajadores así (comprobado el 2026-12-01). Las reglas de cada registro siguen en
 * `delete`, que también se consulta uno por uno (ver AppServiceProvider).
 *
 * La política que lo usa declara `BULK_PERMISSION`: el permiso para borrar, o null si ahí
 * no se borra nada.
 */
trait AuthorizesBulkActions
{
    public function deleteAny(User $user): bool
    {
        return $user->is_super_admin
            || (static::BULK_PERMISSION !== null && $user->hasPermissionTo(static::BULK_PERMISSION));
    }

    public function restore(User $user, Model $record): bool
    {
        return $this->deleteAny($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->deleteAny($user);
    }

    public function forceDelete(User $user, Model $record): bool
    {
        return $user->is_super_admin;
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->is_super_admin;
    }
}
