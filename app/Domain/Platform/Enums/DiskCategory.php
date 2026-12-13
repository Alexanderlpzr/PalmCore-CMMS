<?php

namespace App\Domain\Platform\Enums;

/** En qué se va el disco del servidor. */
enum DiskCategory: string
{
    case UserFiles = 'user_files';
    case Database = 'database';
    case Backups = 'backups';
    case Application = 'application';
    case DeployCache = 'deploy_cache';
    case Logs = 'logs';
    case Temporary = 'temporary';
    case System = 'system';

    public function label(): string
    {
        return match ($this) {
            self::UserFiles => 'Archivos de los usuarios',
            self::Database => 'Base de datos',
            self::Backups => 'Copias de seguridad',
            self::Application => 'La aplicación y sus servicios',
            self::DeployCache => 'Caché de los despliegues',
            self::Logs => 'Registros',
            self::Temporary => 'Temporales y caché de la aplicación',
            self::System => 'Sistema operativo y otros',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::UserFiles => 'Fotos, documentos, firmas y adjuntos que suben las personas.',
            self::Database => 'Todo lo que se registra: órdenes, horas, despachos, auditoría.',
            self::Backups => 'Las copias guardadas en este servidor, sin contar las de Cloudflare.',
            self::Application => 'Fronda, la base de datos, Redis y la entrada web, ya instalados.',
            self::DeployCache => 'Lo que queda de publicar versiones nuevas. Se limpia solo a los siete días.',
            self::Logs => 'La bitácora técnica de la aplicación y del servidor.',
            self::Temporary => 'Archivos de paso, reportes generados y pantallas ya preparadas.',
            self::System => 'Linux, la memoria de respaldo en disco y las herramientas instaladas.',
        };
    }
}
