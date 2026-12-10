<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * El gerente general consulta lo comercial —cuadro cruce, informe de gerencia, despachos,
 * clientes, ofertas y plan— sin cambiar nada (pedido 2026-12-10). Solo commercial.view:
 * registrar y corregir sigue siendo commercial.manage, de la Directora. Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::findOrCreate('commercial.view', 'web');

        foreach (Role::query()->where('name', 'gerencia-general')->pluck('id') as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permission->id, 'role_id' => $roleId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $roleIds = Role::query()->where('name', 'gerencia-general')->pluck('id');
        $permissionIds = Permission::query()->where('name', 'commercial.view')->pluck('id');

        DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->whereIn('permission_id', $permissionIds)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
