<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NominaAdministrativo extends Model
{
    protected $table = 'tb_nomina_administrativos';
    protected $primaryKey = 'id_nomina';
    public $timestamps = false;

    protected $fillable = [
        'numero_documento',
        'nombres',
        'apellidos',
        'cargo',
        'dependencia',
        'correo_institucional',
        'telefono_extension',
        'estado',
        'fecha_cargue',
    ];

    protected $casts = [
        'fecha_cargue' => 'datetime',
    ];
}
