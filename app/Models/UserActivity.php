<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lo que cada persona le pidió al servidor en un día: solicitudes y tiempo de procesador.
 * La escribe RecordUserActivity.
 */
class UserActivity extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'date' => 'immutable_date',
            'last_at' => 'immutable_datetime',
        ];
    }
}
