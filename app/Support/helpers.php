<?php

use App\Infrastructure\Tenancy\CurrentTenant;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

if (! function_exists('current_tenant_id')) {
    function current_tenant_id(): ?string
    {
        return CurrentTenant::id();
    }
}

if (! function_exists('current_tenant')) {
    function current_tenant(): mixed
    {
        return CurrentTenant::get();
    }
}

if (! function_exists('plant_timezone')) {
    function plant_timezone(): string
    {
        $tenant = filament()->getTenant() ?? CurrentTenant::get();

        return $tenant instanceof Tenant ? $tenant->plantTimezone() : 'America/Bogota';
    }
}

if (! function_exists('plant_now')) {
    /**
     * La hora de la planta: la de la empresa a la vista, o la de Colombia si no hay ninguna.
     */
    function plant_now(): Carbon
    {
        return Carbon::now(plant_timezone());
    }
}

if (! function_exists('plant_today')) {
    /**
     * Hoy en la planta, como fecha. El servidor corre en UTC y desde las 7 de la noche de
     * Bogotá `today()` ya es mañana: lo que se anota «hoy» quedaba en el día siguiente.
     *
     * Es la medianoche de esa fecha sin zona, para compararla con las fechas guardadas.
     */
    function plant_today(): Carbon
    {
        return Carbon::parse(plant_now()->toDateString());
    }
}

if (! function_exists('plant_instant')) {
    /**
     * El momento exacto en que el reloj de la planta marca esa fecha y hora. Es con lo que se
     * comparan los momentos que pone el servidor (creado, cerrado, completado): lo cerrado la
     * noche del 31 está guardado con fecha del 1. También es como sale por la API una hora
     * tecleada, para que el celular no la vuelva a correr.
     */
    function plant_instant(?CarbonInterface $date): ?CarbonImmutable
    {
        return $date === null ? null : CarbonImmutable::parse($date->format('Y-m-d H:i:s.u'), plant_timezone())->utc();
    }
}

if (! function_exists('plant_clock')) {
    /**
     * Lo que marca ahora el reloj de la planta, sin zona. Las horas que teclea una persona
     * (inicio de un paro, lectura, fecha planificada, vigencia) se guardan tal como las
     * escribió: esto es lo que se propone en esos campos y con lo que se comparan.
     */
    function plant_clock(): Carbon
    {
        return Carbon::parse(plant_now()->format('Y-m-d H:i:s.u'));
    }
}

if (! function_exists('plant_local')) {
    /**
     * Un momento que puso el servidor (creado, cerrado, firmado), leído en el reloj de la
     * planta: para escribirlo en una pantalla o informe, o para guardarlo junto a horas tecleadas.
     */
    function plant_local(?CarbonInterface $instant): ?Carbon
    {
        return $instant === null ? null : Carbon::parse($instant->copy()->setTimezone(plant_timezone())->format('Y-m-d H:i:s.u'));
    }
}

if (! function_exists('plant_typed')) {
    /**
     * Una hora que llega por la API, como la habría tecleado la persona. El celular manda el
     * momento exacto («2026-12-13T13:00:00Z»); sin zona al final ya es la hora de la planta.
     */
    function plant_typed(mixed $value): mixed
    {
        if (! is_string($value) || ! preg_match('/\d{2}:\d{2}.*(Z|[+-]\d{2}:?\d{2})$/i', $value)) {
            return $value;
        }

        try {
            return plant_local(Carbon::parse($value))->format('Y-m-d H:i:s');
        } catch (InvalidFormatException) {
            return $value;
        }
    }
}

if (! function_exists('persistent_disk')) {
    /**
     * Disk for publicly-referenced persistent assets (photos, logos, QR, docs).
     * Local "public" in development, Cloudflare R2 in production.
     */
    function persistent_disk(): string
    {
        return config('filesystems.persistent_disk', 'public');
    }
}

if (! function_exists('private_files_disk')) {
    /**
     * Disk for access-controlled persistent files (work order media, etc.).
     */
    function private_files_disk(): string
    {
        return config('filesystems.private_disk', 'work_orders_private');
    }
}

if (! function_exists('format_hours_minutes')) {
    /**
     * Formats a decimal hour count as a human "Xh Ymin" string instead of a
     * raw decimal (e.g. 2.5 → "2h 30min", 0.75 → "45min", 3.0 → "3h").
     */
    function format_hours_minutes(null|int|float $hours): ?string
    {
        if ($hours === null) {
            return null;
        }

        $totalMinutes = (int) round($hours * 60);

        if ($totalMinutes <= 0) {
            return null;
        }

        $wholeHours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        return match (true) {
            $wholeHours > 0 && $minutes > 0 => "{$wholeHours}h {$minutes}min",
            $wholeHours > 0 => "{$wholeHours}h",
            default => "{$minutes}min",
        };
    }
}

if (! function_exists('file_signed_url')) {
    /**
     * Build a URL for a stored file. On object storage (S3/R2) a time-limited
     * signed URL is returned so private files are never publicly exposed; on
     * local disks the plain public URL is returned (preserving dev behaviour).
     */
    function file_signed_url(string $disk, ?string $path, int $minutes = 5): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $driver = config("filesystems.disks.{$disk}.driver");

        if ($driver === 's3') {
            return Storage::disk($disk)->temporaryUrl($path, now()->addMinutes($minutes));
        }

        return Storage::disk($disk)->url($path);
    }
}

if (! function_exists('branding_asset')) {
    /**
     * URL de un asset de marca, versionada con la fecha del archivo.
     *
     * El logo, el isotipo y los favicon conservan su nombre entre versiones, así que
     * un navegador que ya los tenía en caché sigue mostrando el anterior aunque el
     * servidor sirva el nuevo. Eso convirtió el cambio de marca en algo que solo veía
     * quien forzara una recarga.
     *
     * La versión es el `filemtime` del archivo dentro de la imagen de Docker: cambia
     * en cada despliegue que toque el asset, y solo entonces.
     */
    function branding_asset(string $path): string
    {
        $url = secure_asset($path);
        $file = public_path($path);

        return is_file($file) ? $url.'?v='.filemtime($file) : $url;
    }
}
