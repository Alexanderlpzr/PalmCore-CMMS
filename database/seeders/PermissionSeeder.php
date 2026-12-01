<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    /**
     * Permissions are global (no team_id) — they represent the system's action catalog.
     * Roles are per-tenant and reference these global permissions.
     *
     * @var list<string>
     */
    private array $permissions = [
        // Users
        'users.view',
        'users.create',
        'users.update',
        'users.delete',
        'users.restore',

        // Tenants
        'tenants.view',
        'tenants.create',
        'tenants.update',
        'tenants.delete',

        // Plants
        'plants.view',
        'plants.create',
        'plants.update',
        'plants.delete',

        // Areas
        'areas.view',
        'areas.create',
        'areas.update',
        'areas.delete',

        // Roles
        'roles.view',
        'roles.assign',
        'roles.revoke',

        // User profiles
        'user-profiles.view',
        'user-profiles.update',

        // Audit & permissions
        'audit-log.view',
        'permissions.manage',

        // Equipment Categories
        'equipment-categories.view',
        'equipment-categories.create',
        'equipment-categories.update',
        'equipment-categories.delete',

        // Manufacturers
        'manufacturers.view',
        'manufacturers.create',
        'manufacturers.update',
        'manufacturers.delete',

        // Suppliers
        'suppliers.view',
        'suppliers.create',
        'suppliers.update',
        'suppliers.delete',

        // Contractors — quien ejecuta el trabajo sin estar en la nómina
        'contractors.view',
        'contractors.create',
        'contractors.update',
        'contractors.delete',

        // Equipment
        'equipment.view',
        'equipment.create',
        'equipment.update',
        'equipment.delete',

        // Equipment Documents
        'equipment-documents.view',
        'equipment-documents.create',
        'equipment-documents.update',
        'equipment-documents.delete',

        // Equipment Photos
        'equipment-photos.view',
        'equipment-photos.create',
        'equipment-photos.update',
        'equipment-photos.delete',

        // Equipment QR Codes
        'equipment-qr.view',
        'equipment-qr.create',
        'equipment-qr.update',

        // Issue Reports (viewed/managed by supervisors+)
        'issue-reports.view',
        'issue-reports.acknowledge',
        'issue-reports.archive',

        // Maintenance Requests
        'maintenance-requests.view',
        'maintenance-requests.create',
        'maintenance-requests.update',
        'maintenance-requests.delete',
        'maintenance-requests.approve',
        'maintenance-requests.review',
        'maintenance-requests.convert',

        // Maintenance Request Comments
        'maintenance-request-comments.view',
        'maintenance-request-comments.create',

        // Maintenance Request Attachments
        'maintenance-request-attachments.create',

        // Work Orders
        'work-orders.view',
        'work-orders.create',
        'work-orders.update',
        'work-orders.delete',
        'work-orders.plan',
        'work-orders.execute',
        'work-orders.verify',
        'work-orders.close',

        // Work Order sub-records
        'work-order-comments.view',
        'work-order-comments.create',
        'work-order-time-logs.create',
        'work-order-parts.create',
        'work-order-signatures.create',

        // Maintenance Plans
        'maintenance-plans.view',
        'maintenance-plans.create',
        'maintenance-plans.update',
        'maintenance-plans.delete',
        'maintenance-plans.activate',

        // Maintenance Plan sub-records
        'maintenance-plan-tasks.create',
        'maintenance-plan-tasks.update',
        'maintenance-checklist-items.create',
        'maintenance-plan-attachments.create',

        // Equipment Meter Readings
        'equipment-meter-readings.view',
        'equipment-meter-readings.create',

        // Paros (A3) — «confirm» es de producción, no de mantenimiento: firmar las
        // horas que se le restan a la planta no es la misma facultad que registrarlas.
        'downtime-events.view',
        'downtime-events.create',
        'downtime-events.update',
        'downtime-events.confirm',

        // Calendario de producción — el denominador de la eficiencia de planta.
        'production-calendar.view',
        'production-calendar.manage',

        // Consumo de energía — los kWh de red, planta eléctrica y turbina.
        'energy.view',
        'energy.manage',

        // Presupuesto de mantenimiento — el denominador del control de gastos.
        'maintenance-budgets.view',
        'maintenance-budgets.manage',

        // Spare Parts
        'spare-parts.view',
        'spare-parts.create',
        'spare-parts.update',
        'spare-parts.delete',

        // Warehouses
        'warehouses.view',
        'warehouses.create',
        'warehouses.update',
        'warehouses.delete',

        // Inventory movements
        'inventory.view',
        'inventory.entry',
        'inventory.exit',
        'inventory.adjust',
        'inventory.transfer',

        // Nómina y personal. El administrador del tenant los tiene todos, incluido
        // `employee-salaries.view`: la empresa decidió que en una extractora de este
        // tamaño el administrador y quien lleva la nómina son la misma persona.
        // `employee-salaries.view` sigue existiendo aparte de `employees.view` porque
        // portería necesita el nombre de quien escanea, no su sueldo.
        // Consultar todo Talento Humano sin cambiar nada: ficha, carpeta, tablero y certificados.
        'human-resources.view',
        'employees.view',
        'employees.create',
        'employees.update',
        'employees.delete',
        'employee-salaries.view',
        'employee-qr.view',
        'employee-qr.create',
        'employee-qr.update',
        'attendance.view',
        'attendance.record',
        'attendance.confirm',
        'payroll-runs.view',
        'payroll-runs.manage',
        'payroll-runs.close',
        'employee-novelties.view',
        'employee-novelties.manage',
        'payroll-parameters.view',
        'payroll-parameters.manage',
        'payroll-concepts.view',
        'payroll-concepts.manage',
        'holidays.view',
        'holidays.manage',

        // Home CMS — institutional content shown on the Inicio portal.
        'announcements.view',
        'announcements.create',
        'announcements.update',
        'announcements.delete',
        'carousel-slides.view',
        'carousel-slides.create',
        'carousel-slides.update',
        'carousel-slides.delete',

        // Hallazgos de SST: verlos, reportarlos y verificarlos, y ejecutar la parte del área.
        'sst-findings.view',
        'sst-findings.manage',
        'sst-findings.execute',

        // Comercial: clientes, ofertas mercantiles y despachos de aceite y palmiste.
        'commercial.view',
        'commercial.manage',
        // Llevar la factura de los despachos: la auxiliar de la Directora.
        'commercial-invoices.manage',
        // Medir los tanques de aceite cada día: producción y la Directora Administrativa.
        'oil-tanks.record',
        // Ver producción sin tocar nada: tanques, maquila e inventario de palmiste.
        'production.view',

        // El tablero de Dirección, que cruza las áreas: solo consulta.
        'management.view',
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ($this->permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
    }
}
