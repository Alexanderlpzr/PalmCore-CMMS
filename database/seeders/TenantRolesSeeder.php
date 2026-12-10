<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\Tenant;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class TenantRolesSeeder extends Seeder
{
    /**
     * Role → permission matrix (complete, all modules).
     * All permissions are global; roles are scoped per tenant via team_id.
     *
     * `administrador-general` controls the whole tenant; `mantenimiento`, `almacen`,
     * `talento-humano`, `porteria`, `sst`, `ambiental`, `produccion`, `direccion-produccion` and `direccion-administrativa`
     * are each one area, and only the platform
     * (is_super_admin) assigns them. The former
     * nine-role matrix (gerencia, plant-manager, ingeniero-mantenimiento,
     * supervisor, tecnico, almacenista, compras, operario) was retired — see the
     * migration that drops them from existing tenants.
     *
     * @var array<string, list<string>>
     */
    private array $rolePermissions = [

        // Full system control within the tenant.
        'administrador-general' => [
            'users.view', 'users.create', 'users.update', 'users.delete', 'users.restore',
            'tenants.view', 'tenants.create', 'tenants.update', 'tenants.delete',
            'plants.view', 'plants.create', 'plants.update', 'plants.delete',
            'areas.view', 'areas.create', 'areas.update', 'areas.delete',
            'roles.view', 'roles.assign', 'roles.revoke',
            'user-profiles.view', 'user-profiles.update',
            'audit-log.view', 'permissions.manage',
            'equipment-categories.view', 'equipment-categories.create', 'equipment-categories.update', 'equipment-categories.delete',
            'manufacturers.view', 'manufacturers.create', 'manufacturers.update', 'manufacturers.delete',
            'suppliers.view', 'suppliers.create', 'suppliers.update', 'suppliers.delete',
            'contractors.view', 'contractors.create', 'contractors.update', 'contractors.delete',
            'equipment.view', 'equipment.create', 'equipment.update', 'equipment.delete',
            'equipment-documents.view', 'equipment-documents.create', 'equipment-documents.update', 'equipment-documents.delete',
            'equipment-photos.view', 'equipment-photos.create', 'equipment-photos.update', 'equipment-photos.delete',
            'equipment-qr.view', 'equipment-qr.create', 'equipment-qr.update',
            'issue-reports.view', 'issue-reports.acknowledge', 'issue-reports.archive',
            'maintenance-requests.view', 'maintenance-requests.create', 'maintenance-requests.update', 'maintenance-requests.delete',
            'maintenance-requests.approve', 'maintenance-requests.review', 'maintenance-requests.convert',
            'maintenance-request-comments.view', 'maintenance-request-comments.create',
            'maintenance-request-attachments.create',
            'work-orders.view', 'work-orders.create', 'work-orders.update', 'work-orders.delete',
            'work-orders.plan', 'work-orders.execute', 'work-orders.verify', 'work-orders.close',
            'work-order-comments.view', 'work-order-comments.create',
            'work-order-time-logs.create', 'work-order-parts.create', 'work-order-signatures.create',
            'maintenance-plans.view', 'maintenance-plans.create', 'maintenance-plans.update', 'maintenance-plans.delete', 'maintenance-plans.activate',
            'maintenance-plan-tasks.create', 'maintenance-plan-tasks.update',
            'maintenance-checklist-items.create', 'maintenance-plan-attachments.create',
            'equipment-meter-readings.view', 'equipment-meter-readings.create',
            'downtime-events.view', 'downtime-events.create', 'downtime-events.update', 'downtime-events.confirm',
            'production-calendar.view', 'production-calendar.manage',
            'energy.view', 'energy.manage',
            'maintenance-budgets.view', 'maintenance-budgets.manage',
            'spare-parts.view', 'spare-parts.create', 'spare-parts.update', 'spare-parts.delete',
            'warehouses.view', 'warehouses.create', 'warehouses.update', 'warehouses.delete',
            'inventory.view', 'inventory.entry', 'inventory.exit', 'inventory.adjust', 'inventory.transfer',
            'announcements.view', 'announcements.create', 'announcements.update', 'announcements.delete',
            'carousel-slides.view', 'carousel-slides.create', 'carousel-slides.update', 'carousel-slides.delete',
            'sst-findings.view', 'sst-findings.manage', 'sst-findings.execute',

            // Sin nómina: la lleva `talento-humano`. Ver la migración
            // 2026_09_18_204030_revoke_payroll_from_tenant_admin, que explica por qué
            // esta es la tercera vuelta de la decisión.
        ],

        /*
         * Quien lleva mantenimiento: equipos, órdenes, planes, paros, horómetros,
         * producción, energía, presupuesto e indicadores. Sin el inventario —es del
         * almacén, que trabaja aparte— y sin administrar usuarios ni roles, que hace
         * Fronda: así nadie se da a sí mismo acceso al almacén o a la nómina. Las OT
         * siguen sacando repuestos del almacén; la salida la ve el almacén en sus
         * movimientos. Proveedores y fabricantes son de los dos.
         * Pedido por El Pajuil el 2026-10-18 para la cuenta mtto@.
         */
        'mantenimiento' => [
            'plants.view', 'plants.create', 'plants.update', 'plants.delete',
            'areas.view', 'areas.create', 'areas.update', 'areas.delete',
            'audit-log.view',
            'equipment-categories.view', 'equipment-categories.create', 'equipment-categories.update', 'equipment-categories.delete',
            'manufacturers.view', 'manufacturers.create', 'manufacturers.update', 'manufacturers.delete',
            'suppliers.view', 'suppliers.create', 'suppliers.update', 'suppliers.delete',
            'contractors.view', 'contractors.create', 'contractors.update', 'contractors.delete',
            'equipment.view', 'equipment.create', 'equipment.update', 'equipment.delete',
            'equipment-documents.view', 'equipment-documents.create', 'equipment-documents.update', 'equipment-documents.delete',
            'equipment-photos.view', 'equipment-photos.create', 'equipment-photos.update', 'equipment-photos.delete',
            'equipment-qr.view', 'equipment-qr.create', 'equipment-qr.update',
            'issue-reports.view', 'issue-reports.acknowledge', 'issue-reports.archive',
            'maintenance-requests.view', 'maintenance-requests.create', 'maintenance-requests.update', 'maintenance-requests.delete',
            'maintenance-requests.approve', 'maintenance-requests.review', 'maintenance-requests.convert',
            'maintenance-request-comments.view', 'maintenance-request-comments.create',
            'maintenance-request-attachments.create',
            'work-orders.view', 'work-orders.create', 'work-orders.update', 'work-orders.delete',
            'work-orders.plan', 'work-orders.execute', 'work-orders.verify', 'work-orders.close',
            'work-order-comments.view', 'work-order-comments.create',
            'work-order-time-logs.create', 'work-order-parts.create', 'work-order-signatures.create',
            'maintenance-plans.view', 'maintenance-plans.create', 'maintenance-plans.update', 'maintenance-plans.delete', 'maintenance-plans.activate',
            'maintenance-plan-tasks.create', 'maintenance-plan-tasks.update',
            'maintenance-checklist-items.create', 'maintenance-plan-attachments.create',
            'equipment-meter-readings.view', 'equipment-meter-readings.create',
            'downtime-events.view', 'downtime-events.create', 'downtime-events.update', 'downtime-events.confirm',
            'production-calendar.view', 'production-calendar.manage',
            'energy.view', 'energy.manage',
            'maintenance-budgets.view', 'maintenance-budgets.manage',
            'announcements.view', 'announcements.create', 'announcements.update', 'announcements.delete',
            'carousel-slides.view', 'carousel-slides.create', 'carousel-slides.update', 'carousel-slides.delete',
            'sst-findings.view', 'sst-findings.execute',
        ],

        /*
         * El rol para quien lleva la nómina y nada más: ve personal, horas, parámetros y
         * liquidaciones, pero ningún equipo ni orden de trabajo. No marca en portería —esa
         * es la única separación de funciones que queda en pie— porque quien liquida las
         * horas no debería ser quien las registra en la puerta.
         */
        'talento-humano' => [
            'employees.view', 'employees.create', 'employees.update', 'employees.delete',
            'employee-salaries.view',
            'employee-qr.view', 'employee-qr.create', 'employee-qr.update',
            'attendance.view', 'attendance.confirm',
            'payroll-runs.view', 'payroll-runs.manage', 'payroll-runs.close',
            'employee-novelties.view', 'employee-novelties.manage',
            'payroll-parameters.view', 'payroll-parameters.manage',
            'payroll-concepts.view', 'payroll-concepts.manage',
            'holidays.view', 'holidays.manage',
        ],

        // Lo mínimo para operar la puerta: marcar y ver lo que marcó. Sin sueldos.
        'porteria' => [
            'employees.view',
            'attendance.view', 'attendance.record',
        ],

        // Quien lleva el almacén: repuestos, existencias, entradas, salidas, conteos,
        // órdenes de compra y proveedores. Ningún equipo, orden de trabajo ni persona.
        'almacen' => [
            'spare-parts.view', 'spare-parts.create', 'spare-parts.update',
            'warehouses.view', 'warehouses.create', 'warehouses.update',
            'inventory.view', 'inventory.entry', 'inventory.exit', 'inventory.adjust', 'inventory.transfer',
            'suppliers.view', 'suppliers.create', 'suppliers.update',
            'manufacturers.view',
        ],

        // Seguridad y salud en el trabajo: reporta los hallazgos, los verifica y corrige
        // los suyos. Pedido por El Pajuil el 2026-11-05 para la cuenta sst@.
        'sst' => [
            'sst-findings.view', 'sst-findings.manage', 'sst-findings.execute',
        ],

        // Gestión ambiental: lo mismo que SST, en su propia cuenta. Pedido 2026-11-10.
        'ambiental' => [
            'sst-findings.view', 'sst-findings.manage', 'sst-findings.execute',
        ],

        // Producción (antes «proceso», 2026-11-19): recibe los hallazgos y corrige los de su
        // área. Cuenta prod@.
        'produccion' => [
            'sst-findings.view', 'sst-findings.execute',
            // Y mide los tanques de aceite cada día (2026-11-18); nada más de lo comercial.
            'oil-tanks.record',
        ],

        // La Directora Administrativa: clientes, ofertas mercantiles, despachos, facturas y
        // cartera. Solo ella: el administrador general no ve las ventas. Pedido 2026-11-17.
        'direccion-administrativa' => [
            'commercial.view', 'commercial.manage', 'oil-tanks.record',
            // Y consulta todo Talento Humano, salarios y carpetas incluidos, sin poder cambiar
            // nada (2026-12-01).
            'human-resources.view', 'employees.view', 'employee-salaries.view', 'employee-qr.view',
            'attendance.view', 'payroll-runs.view', 'employee-novelties.view',
            'payroll-parameters.view', 'payroll-concepts.view', 'holidays.view',
        ],

        // El gerente o la junta: el tablero de Dirección, con los totales de todas las
        // áreas y sin sueldos individuales, y desde 2026-12-10 lo comercial en consulta
        // (cuadro cruce, informe de gerencia, despachos, clientes, ofertas y plan). No
        // cambia nada. No es el «gerencia» retirado en agosto.
        'gerencia-general' => [
            'management.view',
            'commercial.view',
        ],

        // Dirección de Producción: solo consulta (2026-11-19). Ve los tanques, la maquila y el
        // inventario de palmiste, el Dashboard con paros y energía, y los hallazgos; no mide,
        // no registra ni corrige nada, y no ve ventas ni cartera.
        'direccion-produccion' => [
            'production.view', 'production-calendar.view', 'downtime-events.view', 'energy.view', 'sst-findings.view',
        ],

        // La auxiliar de la Directora Administrativa (2026-11-20): ve los despachos y lleva
        // el número, la fecha, el valor y el estado de la factura. Nada más.
        'auxiliar-direccion-administrativa' => [
            'commercial-invoices.manage',
        ],
    ];

    public function run(Tenant $tenant): void
    {
        // Scope all Spatie role queries and creations to this tenant.
        setPermissionsTeamId($tenant->id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ($this->rolePermissions as $roleName => $permissions) {
            $role = Role::firstOrCreate([
                'name' => $roleName,
                'guard_name' => 'web',
                'team_id' => $tenant->id,
            ]);

            $role->syncPermissions($permissions);
        }
    }
}
