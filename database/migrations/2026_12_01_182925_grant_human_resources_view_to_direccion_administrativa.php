<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * La Directora Administrativa consulta todo Talento Humano —salarios y carpetas incluidos—
 * sin poder cambiar nada (pedido 2026-12-01). Solo permisos de ver: ninguno de crear,
 * editar, confirmar, liquidar ni marcar. Idempotente.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'human-resources.view', 'employees.view', 'employee-salaries.view', 'employee-qr.view',
        'attendance.view', 'payroll-runs.view', 'employee-novelties.view',
        'payroll-parameters.view', 'payroll-concepts.view', 'holidays.view',
    ];

    public function up(): void
    {
        $roleIds = Role::query()->where('name', 'direccion-administrativa')->pluck('id');

        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::findOrCreate($name, 'web');

            foreach ($roleIds as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permission->id, 'role_id' => $roleId]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $roleIds = Role::query()->where('name', 'direccion-administrativa')->pluck('id');
        $permissionIds = Permission::query()->whereIn('name', self::PERMISSIONS)->pluck('id');

        DB::table('role_has_permissions')->whereIn('role_id', $roleIds)->whereIn('permission_id', $permissionIds)->delete();
        Permission::query()->where('name', 'human-resources.view')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
