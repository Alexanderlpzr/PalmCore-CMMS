<?php

namespace App\Domain\Platform\Services;

use App\Models\StorageUsage;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * De quién son los archivos que ocupan el disco.
 *
 * El tamaño sale del disco y no de las columnas `file_size`: las fotos de las órdenes y de
 * las novedades, que son casi todo el peso, nunca lo guardaron. De la base sale a quién
 * pertenece cada ruta.
 *
 * Un archivo que ninguna tabla reclama se cuenta igual, sin persona: ocupa lo mismo.
 */
class StorageUsageService
{
    /** Las copias de seguridad, por su nombre: «2026-12-13-01-00-05.zip». */
    private const BACKUP_FILE = '/\/\d{4}(-\d{2}){5}\.zip$/';

    /** Archivos de paso: se suben para leerse una vez y se borran. */
    private const TEMPORARY_FOLDERS = [
        'livewire-tmp', 'importaciones-horas', 'commercial-imports', 'sst-imports', 'platform-health', 'platform-server',
    ];

    /** Qué son, según la carpeta donde quedan. */
    private const KINDS = [
        'work-order-photos' => 'Órdenes de trabajo',
        'work-order-attachments' => 'Órdenes de trabajo',
        'work-orders' => 'Órdenes de trabajo',
        'maintenance-attachments' => 'Solicitudes y planes',
        'maintenance-plan-attachments' => 'Solicitudes y planes',
        'issue-reports' => 'Reportes de novedad',
        'sst-findings' => 'Hallazgos SST',
        'equipment-photos' => 'Equipos',
        'equipment-documents' => 'Equipos',
        'employee-documents' => 'Talento Humano',
        'certificates' => 'Talento Humano',
        'equipment-qr' => 'Códigos QR',
        'employee-qr' => 'Códigos QR',
        'carousel' => 'Portadas y avisos',
        'announcements' => 'Portadas y avisos',
        'institutional' => 'Portadas y avisos',
        'login' => 'Portadas y avisos',
    ];

    /**
     * Dónde está escrita cada ruta: tabla, columna, empresa y persona. Las fotos de
     * «después» son de quien cerró la orden, y si no consta, de quien la creó.
     *
     * @var list<array{0: string, 1: string, 2: ?string, 3: ?string}>
     */
    private const OWNERS = [
        ['work_orders', 'before_photos', 'tenant_id', 'created_by'],
        ['work_orders', 'after_photos', 'tenant_id', 'coalesce(completed_by, created_by)'],
        ['equipment_issue_reports', 'photo_path', 'tenant_id', 'reporter_user_id'],
        ['work_order_attachments', 'file_path', 'tenant_id', 'uploaded_by'],
        ['work_order_signatures', 'image_path', 'tenant_id', 'user_id'],
        ['work_order_checklist_results', 'photo_path', 'tenant_id', 'recorded_by'],
        ['maintenance_request_attachments', 'file_path', 'tenant_id', 'uploaded_by'],
        ['maintenance_plan_attachments', 'file_path', 'tenant_id', 'uploaded_by'],
        ['equipment_photos', 'file_path', 'tenant_id', 'uploaded_by'],
        ['equipment_documents', 'file_path', 'tenant_id', 'uploaded_by'],
        ['sst_findings', 'photo_before_path', 'tenant_id', 'created_by'],
        ['sst_findings', 'photo_after_path', 'tenant_id', null],
        ['sst_finding_tasks', 'evidence_paths', 'tenant_id', 'executed_by'],
        ['hr_employee_documents', 'file_path', 'tenant_id', 'uploaded_by'],
        ['announcements', 'image_path', 'tenant_id', 'created_by'],
        ['carousel_slides', 'image_path', 'tenant_id', null],
        ['institutional_contents', 'image_path', null, 'created_by'],
        ['user_profiles', 'avatar_path', null, 'user_id'],
    ];

    /**
     * Recorre los archivos, rehace el reparto por empresa y por persona, y devuelve cuánto
     * del disco de este servidor es de cada cosa.
     *
     * @return array{user_files: int, backups: int, temporary: int}
     */
    public function measure(): array
    {
        $totals = ['user_files' => 0, 'backups' => 0, 'temporary' => 0];
        $owners = $this->owners();
        $tenants = Tenant::withTrashed()->pluck('id')->flip();
        $usages = [];

        foreach ($this->disks() as $disk) {
            // Lo que vive en la nube es de alguien, pero no ocupa este disco.
            $onThisServer = config("filesystems.disks.{$disk}.driver") === 'local';

            foreach (Storage::disk($disk)->listContents('', true) as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $path = $file->path();
                $bytes = (int) $file->fileSize();
                $category = $this->category($disk, $path);

                if ($onThisServer) {
                    $totals[$category] += $bytes;
                }

                if ($category !== 'user_files') {
                    continue;
                }

                [$tenantId, $userId] = $owners[$path] ?? [$this->tenantInPath($path, $tenants), null];
                $kind = self::KINDS[Str::before($path, '/')] ?? 'Otros';
                $key = "{$tenantId}|{$userId}|{$kind}";

                $usages[$key] ??= ['tenant_id' => $tenantId, 'user_id' => $userId, 'kind' => $kind, 'bytes' => 0, 'files' => 0];
                $usages[$key]['bytes'] += $bytes;
                $usages[$key]['files']++;
            }
        }

        DB::transaction(function () use ($usages): void {
            // Dos mediciones a la vez —la de cada cuarto de hora y «Medir ahora»— dejarían el
            // reparto por duplicado: cada una borra lo que ve, y no ve lo de la otra.
            DB::statement('lock table storage_usages in share row exclusive mode');

            StorageUsage::query()->delete();

            foreach (array_chunk(array_values($usages), 500) as $rows) {
                StorageUsage::query()->insert(array_map(
                    fn (array $row): array => ['id' => (string) Str::uuid7()] + $row,
                    $rows,
                ));
            }
        });

        return $totals;
    }

    /** @return list<string> */
    private function disks(): array
    {
        return array_values(array_unique([persistent_disk(), private_files_disk(), 'local', 'reports']));
    }

    /** @return 'user_files'|'backups'|'temporary' */
    private function category(string $disk, string $path): string
    {
        return match (true) {
            (bool) preg_match(self::BACKUP_FILE, $path) => 'backups',
            // Los reportes se generan, se descargan y se borran cada noche.
            $disk === 'reports',
            str_starts_with(basename($path), '.'),
            str_starts_with($path, 'equipment-photos/tmp/'),
            in_array(Str::before($path, '/'), self::TEMPORARY_FOLDERS, true) => 'temporary',
            default => 'user_files',
        };
    }

    /**
     * Muchas carpetas llevan el identificador de la empresa: «equipment-qr/{empresa}/…».
     *
     * @param  Collection<string, int>  $tenants
     */
    private function tenantInPath(string $path, Collection $tenants): ?string
    {
        foreach (explode('/', $path) as $segment) {
            if ($tenants->has($segment)) {
                return $segment;
            }
        }

        return null;
    }

    /** @return array<string, array{0: ?string, 1: ?string}> ruta => [empresa, persona] */
    private function owners(): array
    {
        $owners = [];

        foreach (self::OWNERS as [$table, $column, $tenant, $user]) {
            $rows = DB::table($table)
                ->whereNotNull($column)
                ->selectRaw("{$column} as path, ".($tenant ?? 'null').' as tenant_id, '.($user ?? 'null').' as user_id')
                ->cursor();

            foreach ($rows as $row) {
                // Una ruta suelta, o la lista de fotos de una orden.
                $paths = str_starts_with((string) $row->path, '[') ? (array) json_decode($row->path, true) : [$row->path];

                foreach ($paths as $path) {
                    if (is_string($path) && $path !== '') {
                        $owners[$path] ??= [$row->tenant_id, $row->user_id];
                    }
                }
            }
        }

        return $owners;
    }
}
