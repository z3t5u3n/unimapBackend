<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Administrativo extends Model
{
    protected $table = 'tb_administrativo';
    protected $primaryKey = 'id_administrativo';
    public $timestamps = false;

    protected $fillable = [
        'id_usuario',
        'cargo',
        'dependencia',
        'correo_institucional',
        'telefono_extension',
        'fecha_registro',
    ];

    protected $casts = [
        'fecha_registro' => 'datetime',
    ];

    public function usuario()
    {
        return $this->belongsTo(UsuarioGeneral::class, 'id_usuario', 'id_usuario');
    }
}
