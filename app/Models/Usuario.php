<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Usuario extends Model
{
    protected $table = 'usuarios';
    protected $primaryKey = 'id';

    public $timestamps = false; // no existen created_at/updated_at

    // Si quieres que Laravel trate fecha_creacion como fecha:
    protected $casts = [
        'fecha_creacion' => 'datetime',
        'activo' => 'integer',
    ];

    // Como es legacy, deja esto abierto por ahora
    protected $guarded = [];
}
