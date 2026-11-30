<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SolicitudAdministrativo extends Model
{
    protected $table = 'tb_solicitudes_administrativo';
    protected $primaryKey = 'id_solicitud';
    public $timestamps = false;

    protected $fillable = [
        'id_usuario',
        'numero_documento',
        'nombres',
        'apellidos',
        'correo_solicitante',
        'estado',
        'motivo_rechazo',
        'revisado_por',
        'fecha_solicitud',
        'fecha_resolucion',
    ];

    protected $casts = [
        'fecha_solicitud' => 'datetime',
        'fecha_resolucion' => 'datetime',
    ];

    public function usuario()
    {
        return $this->belongsTo(UsuarioGeneral::class, 'id_usuario', 'id_usuario');
    }
}
