<?php

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;
use App\Policies\Concerns\AuthorizesBulkActions;

class TenantPolicy
{
    use AuthorizesBulkActions;

    protected const ?string BULK_PERMISSION = 'tenants.delete';

    public function viewAny(User $user): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('tenants.view');
    }

    public function view(User $user, Tenant $tenant): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('tenants.view');
    }

    public function create(User $user): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('tenants.create');
    }

    public function update(User $user, Tenant $tenant): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('tenants.update');
    }

    public function delete(User $user, Tenant $tenant): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('tenants.delete');
    }

    public function restore(User $user, Tenant $tenant): bool
    {
        return $user->is_super_admin;
    }

    public function forceDelete(User $user, Tenant $tenant): bool
    {
        return $user->is_super_admin;
    }
}
