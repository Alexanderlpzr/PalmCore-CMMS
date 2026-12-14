<?php

namespace App\Support\Permissions;

/**
 * Cada permiso con su nombre en español, por área del menú (2026-12-12). El código guarda
 * «work-orders.close»; quien arma un rol lee «Cerrar órdenes de trabajo».
 *
 * El nombre dice lo que el código comprueba de verdad, no la traducción de la palabra: por
 * ejemplo, «attendance.confirm» también corrige marcas. Un permiso nuevo en `PermissionSeeder`
 * va aquí; hay una prueba que lo exige.
 */
class PermissionCatalog
{
    public const string FRONDA = 'Reservado a Fronda';

    public const string WITHOUT_EFFECT = 'Sin efecto por ahora';

    public const string OTHER = 'Otros';

    /** @var array<string, array<string, string>> */
    private const array AREAS = [
        'Portal de Inicio' => [
            'announcements.view' => 'Ver anuncios',
            'announcements.create' => 'Crear anuncios',
            'announcements.update' => 'Editar anuncios',
            'announcements.delete' => 'Eliminar anuncios',
            'carousel-slides.view' => 'Ver imágenes del carrusel',
            'carousel-slides.create' => 'Agregar imágenes al carrusel',
            'carousel-slides.update' => 'Editar imágenes del carrusel',
            'carousel-slides.delete' => 'Eliminar imágenes del carrusel',
        ],
        'Dirección' => [
            'management.view' => 'Ver el tablero de Dirección',
        ],
        'Mantenimiento' => [
            'issue-reports.view' => 'Ver reportes de novedad',
            'issue-reports.archive' => 'Archivar reportes de novedad',
            'maintenance-requests.view' => 'Ver solicitudes de mantenimiento',
            'maintenance-requests.create' => 'Crear solicitudes de mantenimiento',
            'maintenance-requests.update' => 'Editar solicitudes de mantenimiento',
            'maintenance-requests.delete' => 'Eliminar solicitudes de mantenimiento',
            'maintenance-requests.review' => 'Revisar solicitudes de mantenimiento',
            'maintenance-requests.approve' => 'Aprobar solicitudes de mantenimiento',
            'maintenance-requests.convert' => 'Convertir solicitudes en órdenes de trabajo',
            'work-orders.view' => 'Ver órdenes de trabajo',
            'work-orders.create' => 'Crear órdenes de trabajo',
            'work-orders.update' => 'Editar órdenes de trabajo',
            'work-orders.execute' => 'Ejecutar las tareas de una orden de trabajo',
            'work-orders.close' => 'Cerrar órdenes de trabajo',
            'work-orders.delete' => 'Eliminar órdenes de trabajo',
            'maintenance-plans.view' => 'Ver planes de mantenimiento',
            'maintenance-plans.create' => 'Crear planes de mantenimiento',
            'maintenance-plans.update' => 'Editar planes de mantenimiento',
            'maintenance-plans.delete' => 'Eliminar planes de mantenimiento',
            'downtime-events.view' => 'Ver paradas de planta',
            'downtime-events.create' => 'Registrar paradas de planta',
            'downtime-events.update' => 'Editar paradas de planta',
            'downtime-events.confirm' => 'Confirmar las horas de las paradas',
            'equipment-meter-readings.view' => 'Ver lecturas de horómetros',
            'equipment-meter-readings.create' => 'Registrar lecturas de horómetros',
            'production-calendar.view' => 'Ver la producción diaria',
            'production-calendar.manage' => 'Registrar la producción diaria',
            'energy.view' => 'Ver el consumo de energía',
            'energy.manage' => 'Registrar el consumo de energía',
            'maintenance-budgets.view' => 'Ver el presupuesto de mantenimiento',
            'maintenance-budgets.manage' => 'Definir el presupuesto de mantenimiento',
        ],
        'Gestión de Activos' => [
            'equipment.view' => 'Ver equipos',
            'equipment.create' => 'Crear equipos',
            'equipment.update' => 'Editar equipos',
            'equipment.delete' => 'Eliminar equipos',
            'equipment-categories.view' => 'Ver categorías de equipos',
            'equipment-categories.create' => 'Crear categorías de equipos',
            'equipment-categories.update' => 'Editar categorías de equipos',
            'equipment-categories.delete' => 'Eliminar categorías de equipos',
            'equipment-documents.view' => 'Ver documentos de equipos',
            'equipment-documents.create' => 'Agregar documentos de equipos',
            'equipment-documents.update' => 'Editar documentos de equipos',
            'equipment-documents.delete' => 'Eliminar documentos de equipos',
            'equipment-photos.view' => 'Ver fotos de equipos',
            'equipment-photos.create' => 'Agregar fotos de equipos',
            'equipment-photos.update' => 'Editar fotos de equipos',
            'equipment-photos.delete' => 'Eliminar fotos de equipos',
            'plants.view' => 'Ver plantas',
            'plants.create' => 'Crear plantas',
            'plants.update' => 'Editar plantas',
            'plants.delete' => 'Eliminar plantas',
            'areas.view' => 'Ver secciones',
            'areas.create' => 'Crear secciones',
            'areas.update' => 'Editar secciones',
            'areas.delete' => 'Eliminar secciones',
            'manufacturers.view' => 'Ver fabricantes',
            'manufacturers.create' => 'Crear fabricantes',
            'manufacturers.update' => 'Editar fabricantes',
            'manufacturers.delete' => 'Eliminar fabricantes',
            'suppliers.view' => 'Ver proveedores',
            'suppliers.create' => 'Crear proveedores',
            'suppliers.update' => 'Editar proveedores',
            'suppliers.delete' => 'Eliminar proveedores',
            'contractors.view' => 'Ver contratistas',
            'contractors.create' => 'Crear contratistas',
            'contractors.update' => 'Editar contratistas',
            'contractors.delete' => 'Eliminar contratistas',
        ],
        'Inventario' => [
            'inventory.view' => 'Ver existencias, kardex y reportes de almacén',
            'inventory.entry' => 'Registrar entradas al almacén',
            'inventory.exit' => 'Registrar salidas y despachar a órdenes de trabajo',
            'inventory.adjust' => 'Hacer conteos y ajustar existencias',
            'spare-parts.view' => 'Ver repuestos',
            'spare-parts.create' => 'Crear repuestos',
            'spare-parts.update' => 'Editar repuestos',
            'spare-parts.delete' => 'Eliminar repuestos',
            'warehouses.view' => 'Ver almacenes',
            'warehouses.create' => 'Crear almacenes',
            'warehouses.update' => 'Editar almacenes',
            'warehouses.delete' => 'Eliminar almacenes',
        ],
        'Seguridad y Salud en el Trabajo' => [
            'sst-findings.view' => 'Ver hallazgos',
            'sst-findings.manage' => 'Reportar y verificar hallazgos',
            'sst-findings.execute' => 'Corregir los hallazgos de su área',
        ],
        'Comercial' => [
            'commercial.view' => 'Ver lo comercial: despachos, clientes, ofertas y cuadro cruce',
            'commercial.manage' => 'Registrar y editar lo comercial',
            'commercial-invoices.manage' => 'Llevar las facturas de los despachos',
        ],
        'Producción' => [
            'production.view' => 'Ver tanques, maquila e inventario de palmiste',
            'oil-tanks.record' => 'Medir los tanques de aceite',
        ],
        'Talento Humano' => [
            'human-resources.view' => 'Consultar todo Talento Humano, sin cambiar nada',
            'employees.view' => 'Ver trabajadores',
            'employees.create' => 'Crear trabajadores',
            'employees.update' => 'Editar trabajadores y su carpeta',
            'employees.delete' => 'Eliminar trabajadores',
            'employee-salaries.view' => 'Ver salarios',
            'employee-qr.update' => 'Reemitir carnés',
            'attendance.view' => 'Ver marcas y horas',
            'attendance.record' => 'Marcar entradas y salidas en portería',
            'attendance.confirm' => 'Corregir marcas y confirmar horas',
            'employee-novelties.view' => 'Ver novedades, bonos y descuentos',
            'employee-novelties.manage' => 'Registrar novedades, bonos y descuentos',
            'payroll-runs.view' => 'Ver nóminas',
            'payroll-runs.manage' => 'Crear y calcular nóminas',
            'payroll-runs.close' => 'Cerrar y reabrir nóminas',
            'payroll-parameters.view' => 'Ver parámetros de nómina',
            'payroll-parameters.manage' => 'Cambiar parámetros de nómina',
            'payroll-concepts.view' => 'Ver conceptos de nómina',
            'payroll-concepts.manage' => 'Cambiar conceptos de nómina',
            'holidays.view' => 'Ver festivos',
            'holidays.manage' => 'Cambiar festivos',
        ],
        // Estas pantallas solo abren para el superadministrador, con permiso o sin él.
        self::FRONDA => [
            'users.view' => 'Ver usuarios',
            'users.create' => 'Crear usuarios',
            'users.update' => 'Editar usuarios',
            'users.delete' => 'Eliminar usuarios',
            'users.restore' => 'Recuperar usuarios eliminados',
            'roles.view' => 'Ver roles',
            'roles.assign' => 'Asignar roles',
            'roles.revoke' => 'Quitar roles',
            'permissions.manage' => 'Ver el catálogo de permisos',
            'audit-log.view' => 'Ver el historial de cambios',
            'tenants.view' => 'Ver empresas',
            'tenants.create' => 'Crear empresas',
            'tenants.update' => 'Editar empresas',
            'tenants.delete' => 'Eliminar empresas',
        ],
        // Existen en el catálogo, pero ninguna pantalla los consulta. Al empezar a usar uno,
        // pásalo a su área.
        self::WITHOUT_EFFECT => [
            'issue-reports.acknowledge' => 'Dar por recibido un reporte de novedad',
            'maintenance-request-comments.view' => 'Ver comentarios de solicitudes',
            'maintenance-request-comments.create' => 'Comentar solicitudes',
            'maintenance-request-attachments.create' => 'Adjuntar archivos a solicitudes',
            'work-orders.plan' => 'Planificar órdenes de trabajo',
            'work-orders.verify' => 'Verificar órdenes de trabajo',
            'work-order-comments.view' => 'Ver comentarios de órdenes de trabajo',
            'work-order-comments.create' => 'Comentar órdenes de trabajo',
            'work-order-time-logs.create' => 'Registrar horas en órdenes de trabajo',
            'work-order-parts.create' => 'Agregar repuestos a órdenes de trabajo',
            'work-order-signatures.create' => 'Firmar órdenes de trabajo',
            'maintenance-plans.activate' => 'Activar planes de mantenimiento',
            'maintenance-plan-tasks.create' => 'Agregar tareas a planes',
            'maintenance-plan-tasks.update' => 'Editar tareas de planes',
            'maintenance-checklist-items.create' => 'Agregar puntos a listas de chequeo',
            'maintenance-plan-attachments.create' => 'Adjuntar archivos a planes',
            'equipment-qr.view' => 'Ver códigos QR de equipos',
            'equipment-qr.create' => 'Generar códigos QR de equipos',
            'equipment-qr.update' => 'Cambiar códigos QR de equipos',
            'inventory.transfer' => 'Trasladar entre almacenes',
            'employee-qr.view' => 'Ver carnés',
            'employee-qr.create' => 'Crear carnés',
            'user-profiles.view' => 'Ver perfiles de usuario',
            'user-profiles.update' => 'Editar perfiles de usuario',
        ],
    ];

    /** @return array<string, array<string, string>> Área => [permiso => nombre] */
    public static function areas(): array
    {
        return self::AREAS;
    }

    /** @return array<string, string> Permiso => nombre */
    public static function labels(): array
    {
        return array_merge(...array_values(self::AREAS));
    }

    /** El nombre en español; si el permiso no está aquí, el código tal cual. */
    public static function label(string $permission): string
    {
        return self::labels()[$permission] ?? $permission;
    }

    public static function area(string $permission): string
    {
        foreach (self::AREAS as $area => $permissions) {
            if (isset($permissions[$permission])) {
                return $area;
            }
        }

        return self::OTHER;
    }

    /** @return array<string, string> Para un filtro: área => área */
    public static function areaOptions(): array
    {
        return array_combine(array_keys(self::AREAS), array_keys(self::AREAS));
    }

    /**
     * Los permisos cuyo nombre contiene lo escrito, sin distinguir tildes ni mayúsculas.
     *
     * @return list<string>
     */
    public static function search(string $text): array
    {
        $normalize = fn (string $value): string => str($value)->ascii()->lower()->toString();

        return array_keys(array_filter(
            self::labels(),
            fn (string $label): bool => str_contains($normalize($label), $normalize($text)),
        ));
    }
}
