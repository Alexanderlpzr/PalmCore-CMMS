<?php

namespace App\Policies;

use App\Models\Permission;
use App\Models\User;
use App\Policies\Concerns\AuthorizesBulkActions;

class PermissionPolicy
{
    use AuthorizesBulkActions;

    protected const ?string BULK_PERMISSION = null;

    public function viewAny(User $user): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('permissions.manage');
    }

    public function view(User $user, Permission $permission): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('permissions.manage');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Permission $permission): bool
    {
        return false;
    }

    public function delete(User $user, Permission $permission): bool
    {
        return false;
    }

    public function restore(User $user, Permission $permission): bool
    {
        return false;
    }

    public function forceDelete(User $user, Permission $permission): bool
    {
        return false;
    }
}
