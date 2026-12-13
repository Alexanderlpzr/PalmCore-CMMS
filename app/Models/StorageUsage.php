<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Cuánto ocupan los archivos de cada empresa y de cada persona. Se rehace entera en cada
 * medición: es una foto del disco, no un historial.
 */
class StorageUsage extends Model
{
    use HasUuids;

    public $timestamps = false;
}
