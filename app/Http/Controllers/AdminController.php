<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\UsuarioGeneral;
use App\Models\InicioSesion;
use App\Models\LugarRecorrido;
use App\Models\TipoUsuario;
use App\Models\ReporteMapa;
use App\Models\Admin;
use App\Models\AdminSesion;
use App\Models\AdminAuditoria;
use App\Models\Notificacion;
use App\Models\Encuesta;
use App\Models\RespuestaEncuesta;
use App\Models\Tester;
use App\Models\ConfiguracionModulo;
use App\Models\TelemetriaCargaUnity;
use App\Models\Administrativo;
use App\Models\NominaAdministrativo;
use App\Models\SolicitudAdministrativo;
use Illuminate\Support\Facades\Http;

class AdminController extends Controller
{
    /**
     * Iniciar sesión de administrador
     */
    public function loginAdmin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ], [
            'username.required' => 'Por favor ingrese su usuario o correo administrativo.',
            'password.required' => 'Por favor ingrese su contraseña.',
        ]);

        $admin = Admin::where('username', $validated['username'])->first();

        if (!$admin || !Hash::check($validated['password'], $admin->password)) {
            return response()->json([
                'message' => 'Credenciales administrativas inválidas. Verifique su usuario y contraseña.',
            ], 401);
        }

        if (!$admin->activo) {
            return response()->json([
                'message' => 'Esta cuenta de administrador se encuentra inactiva.',
            ], 403);
        }

        // Actualizar último acceso
        $admin->ultimo_acceso = now();
        $admin->save();

        // 1. Registrar sesión en tb_admin_sesiones
        $sesion = AdminSesion::create([
            'id_admin' => $admin->id_admin,
            'username' => $admin->username,
            'ip_acceso' => $request->ip(),
            'dispositivo' => substr($request->userAgent() ?? 'Navegador Web', 0, 255),
            'fecha_inicio' => now(),
            'estado' => 'activa',
        ]);

        // 2. Registrar auditoría de inicio de sesión en tb_admin_auditoria
        AdminAuditoria::create([
            'id_admin' => $admin->id_admin,
            'admin_username' => $admin->username,
            'tipo_accion' => 'INICIO_SESION',
            'modulo' => 'Seguridad',
            'descripcion' => "Inicio de sesión exitoso del administrador '{$admin->username}' ({$admin->nombre}).",
            'detalles_json' => [
                'ip' => $request->ip(),
                'dispositivo' => $request->userAgent(),
                'id_sesion' => $sesion->id_sesion,
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        return response()->json([
            'message' => 'Bienvenido al panel administrativo de UniMap, ' . $admin->nombre,
            'admin' => [
                'id_admin' => $admin->id_admin,
                'username' => $admin->username,
                'nombre' => $admin->nombre,
                'rol' => $admin->rol,
            ],
            'id_sesion' => $sesion->id_sesion,
        ], 200);
    }

    /**
     * Cerrar sesión de administrador
     */
    public function logoutAdmin(Request $request): JsonResponse
    {
        $idSesion = $request->input('id_sesion');
        $username = $request->input('admin_username', 'admin@Unimap');

        if ($idSesion) {
            $sesion = AdminSesion::find($idSesion);
            if ($sesion && $sesion->estado === 'activa') {
                $sesion->fecha_cierre = now();
                $sesion->estado = 'cerrada';
                $sesion->save();
            }
        }

        // Registrar auditoría de cierre de sesión
        $admin = Admin::where('username', $username)->first();
        AdminAuditoria::create([
            'id_admin' => $admin ? $admin->id_admin : null,
            'admin_username' => $username,
            'tipo_accion' => 'CIERRE_SESION',
            'modulo' => 'Seguridad',
            'descripcion' => "Cierre de sesión voluntario del administrador '{$username}'.",
            'detalles_json' => [
                'id_sesion' => $idSesion,
                'ip' => $request->ip(),
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        return response()->json([
            'message' => 'Sesión administrativa cerrada exitosamente.',
        ], 200);
    }

    /**
     * Registrar nuevo administrador
     */
    public function crearAdmin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'username' => 'required|string|max:100|unique:tb_admins,username',
            'nombre' => 'required|string|max:150',
            'password' => 'required|string|min:6',
            'rol' => 'nullable|string|max:50',
            'creador_username' => 'nullable|string',
        ], [
            'username.unique' => 'Este nombre de usuario / correo ya se encuentra registrado.',
            'password.min' => 'La contraseña debe tener al menos 6 caracteres.',
        ]);

        $creadorUsername = $validated['creador_username'] ?? 'admin@Unimap';
        $adminCreador = Admin::where('username', $creadorUsername)->first();

        $nuevoAdmin = Admin::create([
            'username' => $validated['username'],
            'nombre' => $validated['nombre'],
            'password' => Hash::make($validated['password']),
            'rol' => $validated['rol'] ?? 'administrador',
            'activo' => true,
        ]);

        // Registrar auditoría
        AdminAuditoria::create([
            'id_admin' => $adminCreador ? $adminCreador->id_admin : null,
            'admin_username' => $creadorUsername,
            'tipo_accion' => 'REGISTRO_ADMIN',
            'modulo' => 'Gestión Administradores',
            'descripcion' => "Se creó la nueva cuenta de administrador '{$nuevoAdmin->username}' ({$nuevoAdmin->nombre}) con rol '{$nuevoAdmin->rol}'.",
            'detalles_json' => [
                'nuevo_id_admin' => $nuevoAdmin->id_admin,
                'nuevo_username' => $nuevoAdmin->username,
                'rol' => $nuevoAdmin->rol,
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        Cache::forget('admin_dashboard_cache');

        return response()->json([
            'message' => 'Administrador registrado exitosamente.',
            'admin' => [
                'id_admin' => $nuevoAdmin->id_admin,
                'username' => $nuevoAdmin->username,
                'nombre' => $nuevoAdmin->nombre,
                'rol' => $nuevoAdmin->rol,
            ],
        ], 201);
    }

    /**
     * Datos completos para el Dashboard administrativo
     */
    public function dashboard(): JsonResponse
    {
        $payload = Cache::remember('admin_dashboard_cache', 35, function () {
            // 1. Usuarios con sus tipos, documentos asociados y datos de estudiante
            $usuarios = UsuarioGeneral::leftJoin('tb_documentos', 'tb_usuario_general.tipo_documento', '=', 'tb_documentos.id_documento')
            ->leftJoin('tb_tipo_usuario', 'tb_usuario_general.tipo_usuario', '=', 'tb_tipo_usuario.id_tipo')
            ->leftJoin('tb_estudiante', 'tb_usuario_general.id_usuario', '=', 'tb_estudiante.id_usuario')
            ->leftJoin('tb_carreras', 'tb_estudiante.id_carrera', '=', 'tb_carreras.id_carrera')
            ->leftJoin('tb_semestre', 'tb_estudiante.id_semestre', '=', 'tb_semestre.id_semestres')
            ->select(
                'tb_usuario_general.id_general',
                'tb_usuario_general.id_usuario',
                'tb_usuario_general.nombres',
                'tb_usuario_general.apellidos',
                'tb_usuario_general.numero_documento',
                'tb_usuario_general.correo_institucional',
                'tb_carreras.carrera as nombre_carrera',
                'tb_semestre.semestre as nombre_semestre',
                'tb_documentos.tipo_documento as nombre_documento',
                'tb_tipo_usuario.tipo_usuario as nombre_tipo',
                'tb_usuario_general.fecha_sys'
            )
            ->orderBy('tb_usuario_general.id_general', 'desc')
            ->get();

        // 2. Historial de inicios de sesión de estudiantes y visitantes
        $sesiones = InicioSesion::leftJoin('tb_usuario_general', 'tb_inicio_sesion.id_usuario', '=', 'tb_usuario_general.id_usuario')
            ->select(
                'tb_inicio_sesion.id_sesion',
                'tb_inicio_sesion.id_usuario',
                'tb_usuario_general.nombres',
                'tb_usuario_general.apellidos',
                'tb_inicio_sesion.ip_acceso',
                'tb_inicio_sesion.dispositivo',
                'tb_inicio_sesion.fecha_ingreso'
            )
            ->orderBy('tb_inicio_sesion.fecha_ingreso', 'desc')
            ->limit(150)
            ->get();

        // 3. Historial de lugares recorridos / buscados
        $recorridos = LugarRecorrido::leftJoin('tb_usuario_general', 'tb_lugares_recorridos.id_usuario', '=', 'tb_usuario_general.id_usuario')
            ->select(
                'tb_lugares_recorridos.id_recorrido',
                'tb_lugares_recorridos.id_usuario',
                'tb_usuario_general.nombres',
                'tb_usuario_general.apellidos',
                'tb_lugares_recorridos.lugar_mesh',
                'tb_lugares_recorridos.origen_busqueda',
                'tb_lugares_recorridos.fecha_busqueda'
            )
            ->orderBy('tb_lugares_recorridos.fecha_busqueda', 'desc')
            ->limit(150)
            ->get();

        // 4. Reportes de errores / bugs del mapa
        $reportes = ReporteMapa::leftJoin('tb_usuario_general', 'tb_reportes_mapa.id_usuario', '=', 'tb_usuario_general.id_usuario')
            ->select(
                'tb_reportes_mapa.id_reporte',
                'tb_reportes_mapa.id_usuario',
                'tb_usuario_general.nombres',
                'tb_usuario_general.apellidos',
                'tb_reportes_mapa.tipo_error',
                'tb_reportes_mapa.lugar_afectado',
                'tb_reportes_mapa.descripcion',
                'tb_reportes_mapa.estado',
                'tb_reportes_mapa.fecha_reporte'
            )
            ->orderBy('tb_reportes_mapa.fecha_reporte', 'desc')
            ->get();

        // 5. Administradores registrados
        $admins = Admin::select(
                'id_admin',
                'username',
                'nombre',
                'rol',
                'activo',
                'ultimo_acceso',
                'created_at'
            )
            ->orderBy('id_admin', 'asc')
            ->get();

        // 6. Sesiones de administradores
        $adminSesiones = AdminSesion::orderBy('fecha_inicio', 'desc')
            ->limit(100)
            ->get();

        // 7. Auditoría y cambios realizados por administradores
        $adminAuditorias = AdminAuditoria::orderBy('fecha_accion', 'desc')
            ->limit(150)
            ->get();

        // 8. Tipos de usuario registrados
        $tipos = TipoUsuario::all();

        // ==============================================================
        // CÁLCULO DE ESTADÍSTICAS INTELIGENTES
        // ==============================================================

        $driver = DB::connection()->getDriverName();

        // A. Mes con más registros
        $mesesSql = $driver === 'pgsql'
            ? "TO_CHAR(fecha_sys, 'YYYY-MM') as mes_clave, COUNT(*) as cantidad"
            : "DATE_FORMAT(fecha_sys, '%Y-%m') as mes_clave, COUNT(*) as cantidad";
        $mesesGroup = $driver === 'pgsql' ? DB::raw("TO_CHAR(fecha_sys, 'YYYY-MM')") : "mes_clave";

        $mesesRaw = DB::table('tb_usuario_general')
            ->selectRaw($mesesSql)
            ->whereNotNull('fecha_sys')
            ->groupBy($mesesGroup)
            ->orderBy('mes_clave', 'asc')
            ->get();

        $mesesNombres = [
            '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
            '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
            '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre'
        ];

        $estadisticasMeses = [];
        $mesTop = null;
        $maxMesCount = -1;

        foreach ($mesesRaw as $m) {
            $parts = explode('-', $m->mes_clave);
            $nombreMes = isset($parts[1]) && isset($mesesNombres[$parts[1]]) 
                ? $mesesNombres[$parts[1]] . ' ' . $parts[0] 
                : $m->mes_clave;

            $item = [
                'clave' => $m->mes_clave,
                'nombre' => $nombreMes,
                'cantidad' => (int)$m->cantidad,
            ];
            $estadisticasMeses[] = $item;

            if ((int)$m->cantidad > $maxMesCount) {
                $maxMesCount = (int)$m->cantidad;
                $mesTop = $item;
            }
        }

        // B. Día de la semana con más inicios de sesión
        $diasSql = $driver === 'pgsql'
            ? "(EXTRACT(ISODOW FROM fecha_ingreso) - 1)::int as dia_num, COUNT(*) as cantidad"
            : "WEEKDAY(fecha_ingreso) as dia_num, COUNT(*) as cantidad";
        $diasGroup = $driver === 'pgsql' ? DB::raw("(EXTRACT(ISODOW FROM fecha_ingreso) - 1)::int") : "dia_num";

        $diasRaw = DB::table('tb_inicio_sesion')
            ->selectRaw($diasSql)
            ->whereNotNull('fecha_ingreso')
            ->groupBy($diasGroup)
            ->orderBy('dia_num', 'asc')
            ->get();

        $nombresDias = [
            0 => 'Lunes', 1 => 'Martes', 2 => 'Miércoles',
            3 => 'Jueves', 4 => 'Viernes', 5 => 'Sábado', 6 => 'Domingo',
        ];

        $estadisticasDias = [];
        $diaTop = null;
        $maxDiaCount = -1;

        for ($i = 0; $i < 7; $i++) {
            $estadisticasDias[$i] = [
                'dia_num' => $i,
                'nombre' => $nombresDias[$i],
                'cantidad' => 0,
            ];
        }

        foreach ($diasRaw as $d) {
            $num = (int)$d->dia_num;
            if (isset($estadisticasDias[$num])) {
                $cant = (int)$d->cantidad;
                $estadisticasDias[$num]['cantidad'] = $cant;
                if ($cant > $maxDiaCount) {
                    $maxDiaCount = $cant;
                    $diaTop = $estadisticasDias[$num];
                }
            }
        }
        $estadisticasDias = array_values($estadisticasDias);

        // C. Bloques más buscados (usando subconsulta estándar compatible con PostgreSQL y MySQL)
        $bloquesRaw = DB::table(function ($query) {
            $query->from('tb_lugares_recorridos')
                ->selectRaw("
                    CASE 
                        WHEN lugar_mesh LIKE '%-E%' THEN 'Bloque E'
                        WHEN lugar_mesh LIKE '%-D%' THEN 'Bloque D'
                        WHEN lugar_mesh LIKE '%-A%' THEN 'Bloque A'
                        WHEN lugar_mesh LIKE '%-B%' THEN 'Bloque B'
                        WHEN lugar_mesh LIKE '%-C%' THEN 'Bloque C'
                        WHEN lugar_mesh LIKE '%Cafeteria%' THEN 'Cafetería'
                        WHEN lugar_mesh LIKE '%Coliseo%' THEN 'Coliseo'
                        WHEN lugar_mesh LIKE '%GYM%' THEN 'Gimnasio'
                        ELSE 'Otras Zonas'
                    END AS bloque
                ");
        }, 'sub')
        ->select('bloque', DB::raw('COUNT(*) as cantidad'))
        ->groupBy('bloque')
        ->orderBy('cantidad', 'desc')
        ->get();

        $estadisticasBloques = [];
        $bloqueTop = null;
        $totalRecorridosCount = LugarRecorrido::count();

        foreach ($bloquesRaw as $b) {
            $porcentaje = $totalRecorridosCount > 0 
                ? round(((int)$b->cantidad / $totalRecorridosCount) * 100, 1) 
                : 0;
            $item = [
                'bloque' => $b->bloque,
                'cantidad' => (int)$b->cantidad,
                'porcentaje' => $porcentaje,
            ];
            $estadisticasBloques[] = $item;
            if ($bloqueTop === null) {
                $bloqueTop = $item;
            }
        }

        // D. Ranking de Lugares Más Recorridos
        $rankingLugares = DB::table('tb_lugares_recorridos')
            ->select('lugar_mesh', DB::raw('COUNT(*) as total_visitas'))
            ->groupBy('lugar_mesh')
            ->orderBy('total_visitas', 'desc')
            ->limit(20)
            ->get();

        // E. Notificaciones del sistema
        $notificaciones = Notificacion::orderBy('id_notificacion', 'desc')->get();

        // F. Encuestas y métricas de satisfacción
        $encuestas = Encuesta::withCount('respuestas')->orderBy('id_encuesta', 'desc')->get();
        $statsAgregados = DB::table('tb_respuestas_encuesta')
            ->selectRaw('
                COUNT(*) as total,
                COALESCE(ROUND(AVG(calificacion_general), 2), 0) as prom_gen,
                COALESCE(ROUND(AVG(facilidad_uso), 2), 0) as prom_fac,
                COALESCE(ROUND(AVG(calidad_mapa_3d), 2), 0) as prom_mapa,
                SUM(CASE WHEN calificacion_general = 1 THEN 1 ELSE 0 END) as c1,
                SUM(CASE WHEN calificacion_general = 2 THEN 1 ELSE 0 END) as c2,
                SUM(CASE WHEN calificacion_general = 3 THEN 1 ELSE 0 END) as c3,
                SUM(CASE WHEN calificacion_general = 4 THEN 1 ELSE 0 END) as c4,
                SUM(CASE WHEN calificacion_general = 5 THEN 1 ELSE 0 END) as c5
            ')
            ->first();

        $totalRespuestasEncuestas = (int)($statsAgregados->total ?? 0);
        $promedioGeneral = (float)($statsAgregados->prom_gen ?? 0);
        $promedioFacilidad = (float)($statsAgregados->prom_fac ?? 0);
        $promedioMapa3D = (float)($statsAgregados->prom_mapa ?? 0);

        $estrellasCounts = [
            1 => (int)($statsAgregados->c1 ?? 0),
            2 => (int)($statsAgregados->c2 ?? 0),
            3 => (int)($statsAgregados->c3 ?? 0),
            4 => (int)($statsAgregados->c4 ?? 0),
            5 => (int)($statsAgregados->c5 ?? 0),
        ];

        $ultimosComentarios = RespuestaEncuesta::leftJoin('tb_usuario_general', 'tb_respuestas_encuesta.id_usuario', '=', 'tb_usuario_general.id_usuario')
            ->whereNotNull('tb_respuestas_encuesta.comentarios')
            ->where('tb_respuestas_encuesta.comentarios', '!=', '')
            ->select(
                'tb_respuestas_encuesta.id_respuesta',
                'tb_respuestas_encuesta.id_encuesta',
                'tb_respuestas_encuesta.id_usuario',
                'tb_respuestas_encuesta.calificacion_general',
                'tb_respuestas_encuesta.facilidad_uso',
                'tb_respuestas_encuesta.calidad_mapa_3d',
                'tb_respuestas_encuesta.comentarios',
                'tb_respuestas_encuesta.created_at',
                'tb_usuario_general.nombres',
                'tb_usuario_general.apellidos'
            )
            ->orderBy('tb_respuestas_encuesta.created_at', 'desc')
            ->limit(30)
            ->get();

        $encuestasStats = [
            'total_respuestas' => $totalRespuestasEncuestas,
            'promedio_general' => $promedioGeneral,
            'promedio_facilidad' => $promedioFacilidad,
            'promedio_mapa_3d' => $promedioMapa3D,
            'estrellas' => $estrellasCounts,
            'comentarios' => $ultimosComentarios,
        ];

        // G. Testers registrados para el entorno de pruebas
        $testers = Tester::orderBy('id_tester', 'desc')->get();

        return [
            'usuarios' => $usuarios,
            'sesiones' => $sesiones,
            'recorridos' => $recorridos,
            'reportes' => $reportes,
            'admins' => $admins,
            'admin_sesiones' => $adminSesiones,
            'admin_auditorias' => $adminAuditorias,
            'tipos_usuario' => $tipos,
            'ranking_lugares' => $rankingLugares,
            'notificaciones' => $notificaciones,
            'encuestas' => $encuestas,
            'encuestas_stats' => $encuestasStats,
            'testers' => $testers,
            'metricas' => [
                'total_usuarios' => $usuarios->count(),
                'total_sesiones' => InicioSesion::count(),
                'total_recorridos' => $totalRecorridosCount,
                'total_reportes' => $reportes->count(),
                'reportes_pendientes' => $reportes->where('estado', 'pendiente')->count(),
                'reportes_resueltos' => $reportes->where('estado', 'resuelto')->count(),
                'reportes_en_revision' => $reportes->where('estado', 'en_revision')->count(),
                'total_admins' => $admins->count(),
                'total_auditorias' => AdminAuditoria::count(),
                'total_notificaciones' => $notificaciones->count(),
                'total_notificaciones_activas' => $notificaciones->where('activo', true)->count(),
                'total_encuestas_respuestas' => $totalRespuestasEncuestas,
                'satisfaccion_promedio' => $promedioGeneral,
                'total_testers' => $testers->count(),
                'testers_activos' => $testers->where('activo', true)->count(),
                'mes_top' => $mesTop,
                'dia_top' => $diaTop,
                'bloque_top' => $bloqueTop,
            ],
            'estadisticas' => [
                'meses' => $estadisticasMeses,
                'dias_semana' => $estadisticasDias,
                'bloques' => $estadisticasBloques,
            ],
        ];
        });

        return response()->json($payload, 200);
    }

    /**
     * Actualizar estado de un reporte de error / bug con AUDITORÍA AUTOMÁTICA
     */
    public function actualizarEstadoReporte(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'estado' => 'required|in:pendiente,en_revision,resuelto',
            'admin_username' => 'nullable|string',
            'id_admin' => 'nullable|integer',
            'nota_admin' => 'nullable|string',
        ]);

        $reporte = ReporteMapa::find($id);
        if (!$reporte) {
            return response()->json(['message' => 'Reporte no encontrado'], 404);
        }

        $estadoAnterior = $reporte->estado;
        $reporte->estado = $validated['estado'];
        $reporte->save();

        // Extraer identidad del admin
        $adminUsername = $validated['admin_username'] ?? 'admin@Unimap';
        $admin = Admin::where('username', $adminUsername)->first();
        $idAdmin = $admin ? $admin->id_admin : ($validated['id_admin'] ?? null);

        // Determinar tipo de acción descriptiva
        $tipoAccion = ($reporte->estado === 'resuelto') 
            ? 'RESOLUCION_BUG' 
            : 'CAMBIO_ESTADO_REPORTE';

        $descripcion = ($reporte->estado === 'resuelto')
            ? "El administrador '{$adminUsername}' resolvió la incidencia #{$reporte->id_reporte} ('{$reporte->tipo_error}' en '{$reporte->lugar_afectado}')."
            : "El administrador '{$adminUsername}' cambió el estado del reporte #{$reporte->id_reporte} de '{$estadoAnterior}' a '{$reporte->estado}'.";

        if (!empty($validated['nota_admin'])) {
            $descripcion .= " Nota: " . $validated['nota_admin'];
        }

        // Registrar en tb_admin_auditoria con TODOS los datos
        $auditoria = AdminAuditoria::create([
            'id_admin' => $idAdmin,
            'admin_username' => $adminUsername,
            'tipo_accion' => $tipoAccion,
            'modulo' => 'Reportes del Mapa',
            'descripcion' => $descripcion,
            'detalles_json' => [
                'id_reporte' => $reporte->id_reporte,
                'lugar_afectado' => $reporte->lugar_afectado,
                'tipo_error' => $reporte->tipo_error,
                'descripcion_original' => $reporte->descripcion,
                'estado_anterior' => $estadoAnterior,
                'estado_nuevo' => $reporte->estado,
                'nota_admin' => $validated['nota_admin'] ?? null,
                'fecha_reporte' => $reporte->fecha_reporte,
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        Cache::forget('admin_dashboard_cache');

        return response()->json([
            'message' => 'Estado del reporte actualizado exitosamente',
            'reporte' => $reporte,
            'auditoria' => $auditoria,
        ], 200);
    }

    /**
     * Generar y descargar Reporte PDF adaptado a la sección activa o general
     */
    public function generarReportePDF(Request $request)
    {
        $seccion = $request->input('seccion', $request->query('seccion', 'general'));
        $adminUsername = $request->input('admin_username', $request->query('admin_username', 'admin@Unimap'));
        $graficas = $request->input('graficas', []);
        $fechaGeneracion = now()->format('d/m/Y H:i:s');
        $timestamp = now()->format('Ymd_His');

        $data = [
            'seccion' => $seccion,
            'admin_responsable' => $adminUsername,
            'fecha_generacion' => $fechaGeneracion,
            'graficas' => $graficas,
        ];

        $orientacion = 'portrait';
        $fileName = 'Reporte_Graficas_UniMap_' . $timestamp . '.pdf';

        switch ($seccion) {
            case 'usuarios':
                $totalUsuarios = UsuarioGeneral::count();
                $estudiantes = UsuarioGeneral::where('tipo_usuario', 2)->count();
                $visitantes = UsuarioGeneral::where('tipo_usuario', 1)->count();
                $otrosRoles = max(0, $totalUsuarios - $estudiantes - $visitantes);
                $nuevosMes = UsuarioGeneral::whereYear('fecha_sys', now()->year)->whereMonth('fecha_sys', now()->month)->count();

                $distribucionRoles = [
                    ['label' => 'Estudiantes ITFIP', 'cantidad' => $estudiantes, 'porcentaje' => $totalUsuarios > 0 ? round(($estudiantes / $totalUsuarios) * 100, 1) : 0, 'color' => '#2563eb'],
                    ['label' => 'Visitantes / Generales', 'cantidad' => $visitantes, 'porcentaje' => $totalUsuarios > 0 ? round(($visitantes / $totalUsuarios) * 100, 1) : 0, 'color' => '#10b981'],
                    ['label' => 'Otros Roles Institucionales', 'cantidad' => $otrosRoles, 'porcentaje' => $totalUsuarios > 0 ? round(($otrosRoles / $totalUsuarios) * 100, 1) : 0, 'color' => '#8b5cf6'],
                ];

                $driver = DB::connection()->getDriverName();
                $mesesSql = $driver === 'pgsql'
                    ? "TO_CHAR(fecha_sys, 'YYYY-MM') as mes_clave, COUNT(*) as cantidad"
                    : "DATE_FORMAT(fecha_sys, '%Y-%m') as mes_clave, COUNT(*) as cantidad";
                $mesesGroup = $driver === 'pgsql' ? DB::raw("TO_CHAR(fecha_sys, 'YYYY-MM')") : "mes_clave";

                $mesesRaw = DB::table('tb_usuario_general')
                    ->selectRaw($mesesSql)
                    ->whereNotNull('fecha_sys')
                    ->groupBy($mesesGroup)
                    ->orderBy('mes_clave', 'desc')
                    ->limit(6)
                    ->get();

                $distribucionMeses = [];
                foreach ($mesesRaw as $m) {
                    $distribucionMeses[] = [
                        'mes' => $m->mes_clave,
                        'cantidad' => (int)$m->cantidad,
                        'porcentaje' => $totalUsuarios > 0 ? round(((int)$m->cantidad / $totalUsuarios) * 100, 1) : 0,
                    ];
                }

                $data = array_merge($data, [
                    'titulo_seccion' => 'REPORTE GRÁFICO: USUARIOS Y ROLES EN EL SISTEMA',
                    'descripcion_seccion' => 'Análisis gráfico y visual de la comunidad universitaria, distribución de roles y evolución de nuevos registros.',
                    'kpis' => [
                        ['label' => 'Total Usuarios', 'valor' => $totalUsuarios, 'color' => '#0f172a'],
                        ['label' => 'Estudiantes ITFIP', 'valor' => $estudiantes, 'color' => '#2563eb'],
                        ['label' => 'Visitantes / Generales', 'valor' => $visitantes, 'color' => '#10b981'],
                        ['label' => 'Registros este Mes', 'valor' => $nuevosMes, 'color' => '#8b5cf6'],
                    ],
                    'distribucion_roles' => $distribucionRoles,
                    'distribucion_meses' => $distribucionMeses,
                ]);
                $fileName = 'Reporte_Graficas_Usuarios_UniMap_' . $timestamp . '.pdf';
                break;

            case 'sesiones':
                $totalSesiones = InicioSesion::count();
                $sesionesHoy = InicioSesion::whereDate('fecha_ingreso', now()->toDateString())->count();
                $sesionesMovil = InicioSesion::where(function($q) {
                    $q->where('dispositivo', 'LIKE', '%Android%')
                      ->orWhere('dispositivo', 'LIKE', '%iPhone%')
                      ->orWhere('dispositivo', 'LIKE', '%Mobile%');
                })->count();
                $sesionesPC = max(0, $totalSesiones - $sesionesMovil);

                $distribucionDispositivos = [
                    ['label' => 'Computador de Escritorio / PC', 'cantidad' => $sesionesPC, 'porcentaje' => $totalSesiones > 0 ? round(($sesionesPC / $totalSesiones) * 100, 1) : 0, 'color' => '#2563eb'],
                    ['label' => 'Dispositivos Móviles / Smartphones', 'cantidad' => $sesionesMovil, 'porcentaje' => $totalSesiones > 0 ? round(($sesionesMovil / $totalSesiones) * 100, 1) : 0, 'color' => '#f59e0b'],
                ];

                $driver = DB::connection()->getDriverName();
                $diasSql = $driver === 'pgsql'
                    ? "(EXTRACT(ISODOW FROM fecha_ingreso) - 1)::int as dia_num, COUNT(*) as cantidad"
                    : "WEEKDAY(fecha_ingreso) as dia_num, COUNT(*) as cantidad";
                $diasGroup = $driver === 'pgsql' ? DB::raw("(EXTRACT(ISODOW FROM fecha_ingreso) - 1)::int") : "dia_num";

                $diasRaw = DB::table('tb_inicio_sesion')
                    ->selectRaw($diasSql)
                    ->whereNotNull('fecha_ingreso')
                    ->groupBy($diasGroup)
                    ->get();
                $diasNombres = [0 => 'Lunes', 1 => 'Martes', 2 => 'Miércoles', 3 => 'Jueves', 4 => 'Viernes', 5 => 'Sábado', 6 => 'Domingo'];
                $distribucionDias = [];
                foreach ($diasNombres as $num => $nom) {
                    $row = $diasRaw->firstWhere('dia_num', $num);
                    $cant = $row ? (int)$row->cantidad : 0;
                    $porc = $totalSesiones > 0 ? round(($cant / $totalSesiones) * 100, 1) : 0;
                    $distribucionDias[] = ['dia' => $nom, 'cantidad' => $cant, 'porcentaje' => $porc];
                }

                $data = array_merge($data, [
                    'titulo_seccion' => 'REPORTE GRÁFICO: INICIOS DE SESIÓN Y ACCESIBILIDAD',
                    'descripcion_seccion' => 'Métricas gráficas de acceso temporal, distribución por días de la semana y plataformas empleadas por la comunidad.',
                    'kpis' => [
                        ['label' => 'Total Sesiones', 'valor' => $totalSesiones, 'color' => '#0f172a'],
                        ['label' => 'Sesiones Hoy', 'valor' => $sesionesHoy, 'color' => '#2563eb'],
                        ['label' => 'Accesos PC / Desktop', 'valor' => $sesionesPC, 'color' => '#10b981'],
                        ['label' => 'Accesos Móviles', 'valor' => $sesionesMovil, 'color' => '#f59e0b'],
                    ],
                    'distribucion_dispositivos' => $distribucionDispositivos,
                    'distribucion_dias' => $distribucionDias,
                ]);
                $fileName = 'Reporte_Graficas_Sesiones_UniMap_' . $timestamp . '.pdf';
                break;

            case 'recorridos':
                $totalRecorridos = LugarRecorrido::count();
                $lugaresUnicos = DB::table('tb_lugares_recorridos')->distinct('lugar_mesh')->count('lugar_mesh');
                $rankingLugares = DB::table('tb_lugares_recorridos')
                    ->select('lugar_mesh', DB::raw('COUNT(*) as total_visitas'))
                    ->groupBy('lugar_mesh')
                    ->orderBy('total_visitas', 'desc')
                    ->limit(8)
                    ->get();
                $lugarTop = $rankingLugares->first()?->lugar_mesh ?? 'Ninguno';

                $bloquesRaw = DB::table(function ($query) {
                    $query->from('tb_lugares_recorridos')
                        ->selectRaw("
                            CASE 
                                WHEN lugar_mesh LIKE '%-E%' THEN 'Bloque E'
                                WHEN lugar_mesh LIKE '%-D%' THEN 'Bloque D'
                                WHEN lugar_mesh LIKE '%-A%' THEN 'Bloque A'
                                WHEN lugar_mesh LIKE '%-B%' THEN 'Bloque B'
                                WHEN lugar_mesh LIKE '%-C%' THEN 'Bloque C'
                                WHEN lugar_mesh LIKE '%Cafeteria%' THEN 'Cafetería'
                                WHEN lugar_mesh LIKE '%Coliseo%' THEN 'Coliseo'
                                WHEN lugar_mesh LIKE '%GYM%' THEN 'Gimnasio'
                                ELSE 'Otras Zonas'
                            END AS bloque
                        ");
                }, 'sub')
                ->select('bloque', DB::raw('COUNT(*) as cantidad'))
                ->groupBy('bloque')
                ->orderBy('cantidad', 'desc')
                ->get();

                $distribucionBloques = [];
                foreach ($bloquesRaw as $b) {
                    $distribucionBloques[] = [
                        'bloque' => $b->bloque,
                        'cantidad' => (int)$b->cantidad,
                        'porcentaje' => $totalRecorridos > 0 ? round(((int)$b->cantidad / $totalRecorridos) * 100, 1) : 0,
                    ];
                }

                $data = array_merge($data, [
                    'titulo_seccion' => 'REPORTE GRÁFICO: NAVEGACIÓN Y LUGARES MÁS RECORRIDOS',
                    'descripcion_seccion' => 'Consolidado visual de demanda de espacios en el visor 3D, bloques con mayor afluencia y ranking de áreas.',
                    'kpis' => [
                        ['label' => 'Total Recorridos', 'valor' => $totalRecorridos, 'color' => '#0f172a'],
                        ['label' => 'Lugares Únicos', 'valor' => $lugaresUnicos, 'color' => '#2563eb'],
                        ['label' => 'Zona Más Visitada', 'valor' => substr($lugarTop, 0, 16), 'color' => '#10b981'],
                        ['label' => 'Visitas Lugar Top', 'valor' => $rankingLugares->first()?->total_visitas ?? 0, 'color' => '#f59e0b'],
                    ],
                    'ranking_lugares' => $rankingLugares,
                    'distribucion_bloques' => $distribucionBloques,
                ]);
                $fileName = 'Reporte_Graficas_Recorridos_UniMap_' . $timestamp . '.pdf';
                break;

            case 'reportes':
                $totalReportes = ReporteMapa::count();
                $resueltos = ReporteMapa::where('estado', 'resuelto')->count();
                $enRevision = ReporteMapa::where('estado', 'en_revision')->count();
                $pendientes = ReporteMapa::where('estado', 'pendiente')->count();

                $distribucionEstados = [
                    ['label' => 'Incidencias Resueltas', 'cantidad' => $resueltos, 'porcentaje' => $totalReportes > 0 ? round(($resueltos / $totalReportes) * 100, 1) : 0, 'color' => '#15803d'],
                    ['label' => 'Incidencias En Revisión', 'cantidad' => $enRevision, 'porcentaje' => $totalReportes > 0 ? round(($enRevision / $totalReportes) * 100, 1) : 0, 'color' => '#b45309'],
                    ['label' => 'Incidencias Pendientes', 'cantidad' => $pendientes, 'porcentaje' => $totalReportes > 0 ? round(($pendientes / $totalReportes) * 100, 1) : 0, 'color' => '#b91c1c'],
                ];

                $tiposRaw = DB::table('tb_reportes_mapa')
                    ->select('tipo_error', DB::raw('COUNT(*) as total'))
                    ->groupBy('tipo_error')
                    ->orderBy('total', 'desc')
                    ->get();

                $distribucionTipos = [];
                foreach ($tiposRaw as $t) {
                    $distribucionTipos[] = [
                        'tipo' => ucfirst($t->tipo_error ?? 'General'),
                        'cantidad' => (int)$t->total,
                        'porcentaje' => $totalReportes > 0 ? round(((int)$t->total / $totalReportes) * 100, 1) : 0,
                    ];
                }

                $data = array_merge($data, [
                    'titulo_seccion' => 'REPORTE GRÁFICO: INCIDENCIAS Y ESTADO DEL MAPA',
                    'descripcion_seccion' => 'Métricas visuales de resolución de errores reportados, balance de estados técnicos y tipos de falla registrados.',
                    'kpis' => [
                        ['label' => 'Total Reportes', 'valor' => $totalReportes, 'color' => '#0f172a'],
                        ['label' => 'Bugs Resueltos', 'valor' => $resueltos, 'color' => '#15803d'],
                        ['label' => 'En Revisión', 'valor' => $enRevision, 'color' => '#b45309'],
                        ['label' => 'Pendientes', 'valor' => $pendientes, 'color' => '#b91c1c'],
                    ],
                    'distribucion_estados' => $distribucionEstados,
                    'distribucion_tipos' => $distribucionTipos,
                ]);
                $fileName = 'Reporte_Graficas_Incidencias_UniMap_' . $timestamp . '.pdf';
                break;

            case 'admins':
                $admins = Admin::orderBy('id_admin', 'asc')->get();
                $totalAdmins = $admins->count();
                $superadmins = $admins->where('rol', 'superadmin')->count();
                $adminsReg = $admins->where('rol', 'administrador')->count();
                $activos = $admins->where('activo', true)->count();

                $data = array_merge($data, [
                    'titulo_seccion' => 'INFORME DE ADMINISTRADORES DEL SISTEMA',
                    'descripcion_seccion' => 'Listado oficial de cuentas de administración, privilegios asignados, estado y registro de creación.',
                    'kpis' => [
                        ['label' => 'Total Administradores', 'valor' => $totalAdmins, 'color' => '#0f172a'],
                        ['label' => 'Super Administradores', 'valor' => $superadmins, 'color' => '#8b5cf6'],
                        ['label' => 'Administradores Regulares', 'valor' => $adminsReg, 'color' => '#2563eb'],
                        ['label' => 'Cuentas Activas', 'valor' => $activos, 'color' => '#10b981'],
                    ],
                    'registros_admins' => $admins,
                ]);
                $fileName = 'Reporte_Administradores_UniMap_' . $timestamp . '.pdf';
                break;

            case 'auditorias':
                $auditorias = AdminAuditoria::orderBy('fecha_accion', 'desc')->limit(250)->get();
                $totalAuditorias = AdminAuditoria::count();
                $resolucionesBugs = AdminAuditoria::where('tipo_accion', 'RESOLUCION_BUG')->count();
                $cambiosEstado = AdminAuditoria::where('tipo_accion', 'CAMBIO_ESTADO_REPORTE')->count();
                $logins = AdminAuditoria::where('tipo_accion', 'LOGIN_ADMIN')->count();

                $data = array_merge($data, [
                    'titulo_seccion' => 'INFORME DE AUDITORÍA Y TRAZABILIDAD DE CAMBIOS',
                    'descripcion_seccion' => 'Registro inmutable de todas las acciones realizadas por administradores, resoluciones técnicas y accesos.',
                    'kpis' => [
                        ['label' => 'Eventos Auditados', 'valor' => $totalAuditorias, 'color' => '#0f172a'],
                        ['label' => 'Resoluciones de Bugs', 'valor' => $resolucionesBugs, 'color' => '#10b981'],
                        ['label' => 'Cambios de Estado', 'valor' => $cambiosEstado, 'color' => '#2563eb'],
                        ['label' => 'Inicios de Sesión', 'valor' => $logins, 'color' => '#64748b'],
                    ],
                    'registros_auditorias' => $auditorias,
                ]);
                $fileName = 'Reporte_Auditoria_Cambios_UniMap_' . $timestamp . '.pdf';
                break;

            case 'admin_sesiones':
                $adminSesiones = AdminSesion::orderBy('fecha_inicio', 'desc')->limit(200)->get();
                $totalSesionesAdmin = AdminSesion::count();
                $activas = AdminSesion::where('estado', 'activa')->count();
                $cerradas = AdminSesion::where('estado', 'cerrada')->count();
                $adminsConectados = DB::table('tb_admin_sesiones')->distinct('id_admin')->count('id_admin');

                $data = array_merge($data, [
                    'titulo_seccion' => 'INFORME DE SESIONES Y ACCESOS ADMINISTRATIVOS',
                    'descripcion_seccion' => 'Bitácora de seguridad y auditoría de accesos al panel administrativo, direcciones IP y tiempos de actividad.',
                    'kpis' => [
                        ['label' => 'Sesiones Registradas', 'valor' => $totalSesionesAdmin, 'color' => '#0f172a'],
                        ['label' => 'Sesiones Activas', 'valor' => $activas, 'color' => '#10b981'],
                        ['label' => 'Sesiones Cerradas', 'valor' => $cerradas, 'color' => '#64748b'],
                        ['label' => 'Admins Conectados', 'valor' => $adminsConectados, 'color' => '#2563eb'],
                    ],
                    'registros_admin_sesiones' => $adminSesiones,
                ]);
                $fileName = 'Reporte_Sesiones_Admin_UniMap_' . $timestamp . '.pdf';
                break;

            case 'testers':
                $testers = Tester::orderBy('id_tester', 'desc')->get();
                $totalTesters = $testers->count();
                $activos = $testers->where('activo', true)->count();
                $inactivos = $totalTesters - $activos;
                $conAcceso = $testers->whereNotNull('ultimo_acceso')->count();

                $data = array_merge($data, [
                    'titulo_seccion' => 'INFORME DE TESTERS Y ENTORNO DE PRUEBAS',
                    'descripcion_seccion' => 'Control de cuentas de prueba, validadores técnicos de calibración GPS y pruebas en WebGL.',
                    'kpis' => [
                        ['label' => 'Total Testers', 'valor' => $totalTesters, 'color' => '#0f172a'],
                        ['label' => 'Testers Activos', 'valor' => $activos, 'color' => '#10b981'],
                        ['label' => 'Testers Inactivos', 'valor' => $inactivos, 'color' => '#64748b'],
                        ['label' => 'Con Acceso Registrado', 'valor' => $conAcceso, 'color' => '#2563eb'],
                    ],
                    'registros_testers' => $testers,
                ]);
                $fileName = 'Reporte_Testers_UniMap_' . $timestamp . '.pdf';
                break;

            case 'notificaciones':
                $notificaciones = Notificacion::orderBy('id_notificacion', 'desc')->get();
                $totalNotificaciones = $notificaciones->count();
                $activas = $notificaciones->where('activo', true)->count();
                $inactivas = $totalNotificaciones - $activas;
                $avisos = $notificaciones->where('tipo', 'aviso')->count();
                $mantenimientos = $notificaciones->where('tipo', 'mantenimiento')->count();
                $urgentes = $notificaciones->where('tipo', 'urgente')->count();
                $actualizaciones = $notificaciones->where('tipo', 'actualizacion')->count();

                $distribucionTipos = [
                    ['label' => 'Avisos Generales', 'cantidad' => $avisos, 'porcentaje' => $totalNotificaciones > 0 ? round(($avisos / $totalNotificaciones) * 100, 1) : 0, 'color' => '#2563eb'],
                    ['label' => 'Mantenimiento Campus', 'cantidad' => $mantenimientos, 'porcentaje' => $totalNotificaciones > 0 ? round(($mantenimientos / $totalNotificaciones) * 100, 1) : 0, 'color' => '#f59e0b'],
                    ['label' => 'Urgentes / Alertas', 'cantidad' => $urgentes, 'porcentaje' => $totalNotificaciones > 0 ? round(($urgentes / $totalNotificaciones) * 100, 1) : 0, 'color' => '#ef4444'],
                    ['label' => 'Actualizaciones 3D', 'cantidad' => $actualizaciones, 'porcentaje' => $totalNotificaciones > 0 ? round(($actualizaciones / $totalNotificaciones) * 100, 1) : 0, 'color' => '#10b981'],
                ];

                $data = array_merge($data, [
                    'titulo_seccion' => 'INFORME DE NOTIFICACIONES Y COMUNICADOS A USUARIOS',
                    'descripcion_seccion' => 'Registro y monitoreo de avisos, incidencias de mantenimiento y alertas emitidas a la comunidad de UniMap.',
                    'kpis' => [
                        ['label' => 'Total Notificaciones', 'valor' => $totalNotificaciones, 'color' => '#0f172a'],
                        ['label' => 'Activas en el Mapa', 'valor' => $activas, 'color' => '#10b981'],
                        ['label' => 'Inactivas / Archivadas', 'valor' => $inactivas, 'color' => '#64748b'],
                        ['label' => 'Alertas Urgentes', 'valor' => $urgentes, 'color' => '#ef4444'],
                    ],
                    'distribucion_tipos' => $distribucionTipos,
                    'registros_notificaciones' => $notificaciones,
                ]);
                $fileName = 'Reporte_Notificaciones_UniMap_' . $timestamp . '.pdf';
                break;

            case 'encuestas':
                $encuestas = Encuesta::orderBy('id_encuesta', 'desc')->get();
                $respuestas = RespuestaEncuesta::orderBy('created_at', 'desc')->get();
                $totalRespuestas = $respuestas->count();
                $promedioGeneral = $totalRespuestas > 0 ? round($respuestas->avg('calificacion_general'), 2) : 0;
                $promedioFacilidad = $totalRespuestas > 0 ? round($respuestas->avg('facilidad_uso'), 2) : 0;
                $promedioCalidad = $totalRespuestas > 0 ? round($respuestas->avg('calidad_mapa_3d'), 2) : 0;

                $estrellas = [
                    5 => $respuestas->where('calificacion_general', 5)->count(),
                    4 => $respuestas->where('calificacion_general', 4)->count(),
                    3 => $respuestas->where('calificacion_general', 3)->count(),
                    2 => $respuestas->where('calificacion_general', 2)->count(),
                    1 => $respuestas->where('calificacion_general', 1)->count(),
                ];

                $distribucionEstrellas = [];
                foreach ([5, 4, 3, 2, 1] as $star) {
                    $cant = $estrellas[$star];
                    $porc = $totalRespuestas > 0 ? round(($cant / $totalRespuestas) * 100, 1) : 0;
                    $distribucionEstrellas[] = [
                        'estrellas' => $star,
                        'cantidad' => $cant,
                        'porcentaje' => $porc,
                    ];
                }

                $data = array_merge($data, [
                    'titulo_seccion' => 'INFORME DE ENCUESTAS Y SATISFACCIÓN DE USUARIOS',
                    'descripcion_seccion' => 'Evaluación integral de la experiencia estudiantil, usabilidad de navegación 3D y comentarios abiertos.',
                    'kpis' => [
                        ['label' => 'Total Respuestas', 'valor' => $totalRespuestas, 'color' => '#0f172a'],
                        ['label' => 'Promedio General', 'valor' => "{$promedioGeneral} / 5 ★", 'color' => '#f59e0b'],
                        ['label' => 'Facilidad de Uso', 'valor' => "{$promedioFacilidad} / 5 ★", 'color' => '#2563eb'],
                        ['label' => 'Calidad Mapa 3D', 'valor' => "{$promedioCalidad} / 5 ★", 'color' => '#10b981'],
                    ],
                    'distribucion_estrellas' => $distribucionEstrellas,
                    'promedios_dimensiones' => [
                        ['label' => 'Satisfacción General', 'promedio' => $promedioGeneral],
                        ['label' => 'Facilidad de Búsqueda', 'promedio' => $promedioFacilidad],
                        ['label' => 'Rendimiento y Calidad 3D', 'promedio' => $promedioCalidad],
                    ],
                    'comentarios_usuarios' => $respuestas->whereNotNull('comentarios')->take(30),
                ]);
                $fileName = 'Reporte_Encuestas_UniMap_' . $timestamp . '.pdf';
                break;

            default: // General consolidado de todas las 9 secciones
                $auditorias = AdminAuditoria::orderBy('fecha_accion', 'desc')->limit(60)->get();
                $reportes = ReporteMapa::orderBy('fecha_reporte', 'desc')->limit(60)->get();
                $sesiones = AdminSesion::orderBy('fecha_inicio', 'desc')->limit(30)->get();
                $notificaciones = Notificacion::where('activo', true)->get();
                $respuestas = RespuestaEncuesta::all();
                $promGeneral = $respuestas->count() > 0 ? round($respuestas->avg('calificacion_general'), 2) : 0;

                $data = array_merge($data, [
                    'titulo_seccion' => 'INFORME EJECUTIVO GENERAL DEL SISTEMA UNIMAP 3D',
                    'descripcion_seccion' => 'Consolidado global de estadísticas de las 9 secciones: usuarios, sesiones, recorridos, reportes, admins, auditoría, sesiones admin, notificaciones y satisfacción.',
                    'kpis' => [
                        ['label' => 'Total Usuarios', 'valor' => UsuarioGeneral::count(), 'color' => '#0f172a'],
                        ['label' => 'Inicios de Sesión', 'valor' => InicioSesion::count(), 'color' => '#2563eb'],
                        ['label' => 'Recorridos 3D', 'valor' => LugarRecorrido::count(), 'color' => '#10b981'],
                        ['label' => 'Bugs Resueltos', 'valor' => ReporteMapa::where('estado', 'resuelto')->count(), 'color' => '#15803d'],
                        ['label' => 'Admins Activos', 'valor' => Admin::count(), 'color' => '#8b5cf6'],
                        ['label' => 'Acciones Auditadas', 'valor' => AdminAuditoria::count(), 'color' => '#64748b'],
                        ['label' => 'Avisos Activos', 'valor' => $notificaciones->count(), 'color' => '#38bdf8'],
                        ['label' => 'Satisfacción ★', 'valor' => "{$promGeneral} / 5", 'color' => '#f59e0b'],
                    ],
                    'auditorias' => $auditorias,
                    'reportes' => $reportes,
                    'sesiones' => $sesiones,
                    'notificaciones_activas' => $notificaciones,
                ]);
                $fileName = 'Reporte_General_UniMap_' . $timestamp . '.pdf';
                break;
        }

        $pdf = Pdf::loadView('pdf.reporte_admin', $data)
            ->setPaper('a4', $orientacion)
            ->setOption([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => true,
                'defaultFont' => 'Helvetica',
            ]);

        return $pdf->download($fileName);
    }

    // ==============================================================
    // GESTIÓN DE NOTIFICACIONES (AVISOS Y MANTENIMIENTO)
    // ==============================================================
    public function crearNotificacion(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'titulo' => 'required|string|max:200',
            'mensaje' => 'required|string',
            'tipo' => 'required|in:mantenimiento,actualizacion,aviso,urgente',
            'activo' => 'nullable|boolean',
            'admin_username' => 'nullable|string',
        ]);

        $adminUsername = $validated['admin_username'] ?? 'admin@Unimap';
        $notificacion = Notificacion::create([
            'titulo' => $validated['titulo'],
            'mensaje' => $validated['mensaje'],
            'tipo' => $validated['tipo'],
            'activo' => $validated['activo'] ?? true,
            'creado_por' => $adminUsername,
        ]);

        // Auditoría
        AdminAuditoria::create([
            'admin_username' => $adminUsername,
            'tipo_accion' => 'CREAR_NOTIFICACION',
            'modulo' => 'Notificaciones',
            'descripcion' => "El administrador '{$adminUsername}' publicó el aviso '{$notificacion->titulo}' de tipo '{$notificacion->tipo}'.",
            'detalles_json' => [
                'id_notificacion' => $notificacion->id_notificacion,
                'titulo' => $notificacion->titulo,
                'tipo' => $notificacion->tipo,
                'activo' => $notificacion->activo,
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        Cache::forget('admin_dashboard_cache');

        return response()->json([
            'mensaje' => 'Notificación creada exitosamente.',
            'notificacion' => $notificacion,
        ], 201);
    }

    public function toggleNotificacion(Request $request, $id): JsonResponse
    {
        $notificacion = Notificacion::find($id);
        if (!$notificacion) {
            return response()->json(['message' => 'Notificación no encontrada'], 404);
        }

        $notificacion->activo = !$notificacion->activo;
        $notificacion->save();

        $adminUsername = $request->input('admin_username', 'admin@Unimap');
        AdminAuditoria::create([
            'admin_username' => $adminUsername,
            'tipo_accion' => 'TOGGLE_NOTIFICACION',
            'modulo' => 'Notificaciones',
            'descripcion' => "El administrador '{$adminUsername}' " . ($notificacion->activo ? 'activó' : 'desactivó') . " la notificación #{$notificacion->id_notificacion} ('{$notificacion->titulo}').",
            'detalles_json' => [
                'id_notificacion' => $notificacion->id_notificacion,
                'activo' => $notificacion->activo,
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        Cache::forget('admin_dashboard_cache');

        return response()->json([
            'mensaje' => 'Estado de la notificación actualizado.',
            'notificacion' => $notificacion,
        ], 200);
    }

    public function eliminarNotificacion(Request $request, $id): JsonResponse
    {
        $notificacion = Notificacion::find($id);
        if (!$notificacion) {
            return response()->json(['message' => 'Notificación no encontrada'], 404);
        }

        $titulo = $notificacion->titulo;
        $notificacion->delete();

        $adminUsername = $request->input('admin_username', 'admin@Unimap');
        AdminAuditoria::create([
            'admin_username' => $adminUsername,
            'tipo_accion' => 'ELIMINAR_NOTIFICACION',
            'modulo' => 'Notificaciones',
            'descripcion' => "El administrador '{$adminUsername}' eliminó la notificación #{$id} ('{$titulo}').",
            'detalles_json' => ['id_notificacion' => $id, 'titulo' => $titulo],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        Cache::forget('admin_dashboard_cache');

        return response()->json(['mensaje' => 'Notificación eliminada correctamente.'], 200);
    }

    // ==============================================================
    // GESTIÓN DE ENCUESTAS DE SATISFACCIÓN
    // ==============================================================
    public function crearEncuesta(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'titulo' => 'required|string|max:200',
            'descripcion' => 'nullable|string',
            'activo' => 'nullable|boolean',
            'admin_username' => 'nullable|string',
        ]);

        $adminUsername = $validated['admin_username'] ?? 'admin@Unimap';

        // Si se marca como activa, desactivar las anteriores para mantener 1 activa
        if (!empty($validated['activo'])) {
            Encuesta::where('activo', true)->update(['activo' => false]);
        }

        $encuesta = Encuesta::create([
            'titulo' => $validated['titulo'],
            'descripcion' => $validated['descripcion'] ?? null,
            'activo' => $validated['activo'] ?? true,
        ]);

        AdminAuditoria::create([
            'admin_username' => $adminUsername,
            'tipo_accion' => 'CREAR_ENCUESTA',
            'modulo' => 'Encuestas',
            'descripcion' => "El administrador '{$adminUsername}' creó la encuesta de satisfacción '{$encuesta->titulo}'.",
            'detalles_json' => [
                'id_encuesta' => $encuesta->id_encuesta,
                'titulo' => $encuesta->titulo,
                'activo' => $encuesta->activo,
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        Cache::forget('admin_dashboard_cache');

        return response()->json([
            'mensaje' => 'Encuesta creada exitosamente.',
            'encuesta' => $encuesta,
        ], 201);
    }

    public function toggleEncuesta(Request $request, $id): JsonResponse
    {
        $encuesta = Encuesta::find($id);
        if (!$encuesta) {
            return response()->json(['message' => 'Encuesta no encontrada'], 404);
        }

        $nuevoEstado = !$encuesta->activo;

        // Si se activa, desactivar las demás
        if ($nuevoEstado) {
            Encuesta::where('id_encuesta', '!=', $id)->update(['activo' => false]);
        }

        $encuesta->activo = $nuevoEstado;
        $encuesta->save();

        $adminUsername = $request->input('admin_username', 'admin@Unimap');
        AdminAuditoria::create([
            'admin_username' => $adminUsername,
            'tipo_accion' => 'TOGGLE_ENCUESTA',
            'modulo' => 'Encuestas',
            'descripcion' => "El administrador '{$adminUsername}' " . ($encuesta->activo ? 'activó' : 'desactivó') . " la encuesta #{$encuesta->id_encuesta} ('{$encuesta->titulo}').",
            'detalles_json' => [
                'id_encuesta' => $encuesta->id_encuesta,
                'activo' => $encuesta->activo,
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        Cache::forget('admin_dashboard_cache');

        return response()->json([
            'mensaje' => 'Estado de la encuesta actualizado.',
            'encuesta' => $encuesta,
        ], 200);
    }

    public function obtenerEncuestasDashboard(): JsonResponse
    {
        $encuestas = Encuesta::withCount('respuestas')->orderBy('id_encuesta', 'desc')->get();
        $totalRespuestas = RespuestaEncuesta::count();
        $promedioGeneral = $totalRespuestas > 0 ? round(RespuestaEncuesta::avg('calificacion_general'), 2) : 0;
        $promedioFacilidad = $totalRespuestas > 0 ? round(RespuestaEncuesta::avg('facilidad_uso'), 2) : 0;
        $promedioMapa3D = $totalRespuestas > 0 ? round(RespuestaEncuesta::avg('calidad_mapa_3d'), 2) : 0;

        $estrellasCounts = [
            1 => RespuestaEncuesta::where('calificacion_general', 1)->count(),
            2 => RespuestaEncuesta::where('calificacion_general', 2)->count(),
            3 => RespuestaEncuesta::where('calificacion_general', 3)->count(),
            4 => RespuestaEncuesta::where('calificacion_general', 4)->count(),
            5 => RespuestaEncuesta::where('calificacion_general', 5)->count(),
        ];

        $ultimosComentarios = RespuestaEncuesta::leftJoin('tb_usuario_general', 'tb_respuestas_encuesta.id_usuario', '=', 'tb_usuario_general.id_usuario')
            ->whereNotNull('tb_respuestas_encuesta.comentarios')
            ->where('tb_respuestas_encuesta.comentarios', '!=', '')
            ->select(
                'tb_respuestas_encuesta.id_respuesta',
                'tb_respuestas_encuesta.id_encuesta',
                'tb_respuestas_encuesta.id_usuario',
                'tb_respuestas_encuesta.calificacion_general',
                'tb_respuestas_encuesta.facilidad_uso',
                'tb_respuestas_encuesta.calidad_mapa_3d',
                'tb_respuestas_encuesta.comentarios',
                'tb_respuestas_encuesta.created_at',
                'tb_usuario_general.nombres',
                'tb_usuario_general.apellidos'
            )
            ->orderBy('tb_respuestas_encuesta.created_at', 'desc')
            ->limit(50)
            ->get();

        return response()->json([
            'encuestas' => $encuestas,
            'metricas' => [
                'total_respuestas' => $totalRespuestas,
                'promedio_general' => $promedioGeneral,
                'promedio_facilidad' => $promedioFacilidad,
                'promedio_mapa_3d' => $promedioMapa3D,
                'estrellas' => $estrellasCounts,
            ],
            'comentarios' => $ultimosComentarios,
        ], 200);
    }

    /**
     * Obtener configuración actual de visibilidad de módulos para usuarios finales
     */
    public function obtenerConfiguracionModulos(): JsonResponse
    {
        try {
            $config = \Illuminate\Support\Facades\Cache::remember('configuracion_modulos', 600, function () {
                return ConfiguracionModulo::firstOrCreate(
                    ['clave' => 'modulos_usuario'],
                    [
                        'mostrar_mapa_3d' => true,
                        'mostrar_mapa_gps' => true,
                        'mostrar_recorridos' => true,
                    ]
                );
            });

            $datos = [
                'mostrarBotonMapa' => (bool)$config->mostrar_mapa_3d,
                'mostrarBotonGPS' => (bool)$config->mostrar_mapa_gps,
                'mostrarBotonRecorridos' => (bool)$config->mostrar_recorridos,
                'updated_at' => $config->updated_at,
            ];

            return response()->json([
                'success' => true,
                'configuracion' => $datos,
                'config' => $datos,
                'mostrarBotonMapa' => (bool)$config->mostrar_mapa_3d,
                'mostrarBotonGPS' => (bool)$config->mostrar_mapa_gps,
                'mostrarBotonRecorridos' => (bool)$config->mostrar_recorridos,
                'updated_at' => $config->updated_at,
            ], 200);
        } catch (\Exception $e) {
            $default = [
                'mostrarBotonMapa' => true,
                'mostrarBotonGPS' => true,
                'mostrarBotonRecorridos' => true,
            ];
            return response()->json([
                'success' => false,
                'configuracion' => $default,
                'config' => $default,
                ...$default,
                'error' => $e->getMessage(),
            ], 200);
        }
    }

    /**
     * Guardar configuración global de visibilidad de módulos (administrado)
     */
    public function guardarConfiguracionModulos(Request $request): JsonResponse
    {
        try {
            $mostrarMapa = $request->has('mostrarBotonMapa')
                ? $request->boolean('mostrarBotonMapa')
                : ($request->has('mostrar_mapa_3d') ? $request->boolean('mostrar_mapa_3d') : $request->boolean('mostrar_mapa', true));

            $mostrarGPS = $request->has('mostrarBotonGPS')
                ? $request->boolean('mostrarBotonGPS')
                : $request->boolean('mostrar_mapa_gps', true);

            $mostrarRecorridos = $request->has('mostrarBotonRecorridos')
                ? $request->boolean('mostrarBotonRecorridos')
                : $request->boolean('mostrar_recorridos', true);

            $config = ConfiguracionModulo::updateOrCreate(
                ['clave' => 'modulos_usuario'],
                [
                    'mostrar_mapa_3d' => $mostrarMapa,
                    'mostrar_mapa_gps' => $mostrarGPS,
                    'mostrar_recorridos' => $mostrarRecorridos,
                ]
            );
            \Illuminate\Support\Facades\Cache::forget('configuracion_modulos');

            // Registrar auditoría de forma segura (sin fallar si faltan datos de admin)
            try {
                $idAdmin = $request->input('id_admin');
                $adminUser = $request->input('username', 'Admin');

                AdminAuditoria::create([
                    'id_admin' => is_numeric($idAdmin) ? (int)$idAdmin : null,
                    'admin_username' => $adminUser,
                    'tipo_accion' => 'ACTUALIZAR_CONFIG_MODULOS',
                    'modulo' => 'VISIBILIDAD_INTERFAZ',
                    'descripcion' => "Actualización de módulos: Mapa 3D=" . ($mostrarMapa ? 'Visible' : 'Oculto') . ", GPS=" . ($mostrarGPS ? 'Visible' : 'Oculto') . ", Recorridos=" . ($mostrarRecorridos ? 'Visible' : 'Oculto'),
                    'detalles_json' => [
                        'mostrar_mapa_3d' => $mostrarMapa,
                        'mostrar_mapa_gps' => $mostrarGPS,
                        'mostrar_recorridos' => $mostrarRecorridos,
                    ],
                    'ip_origen' => $request->ip(),
                ]);
            } catch (\Exception $eAudit) {
                // Silencioso para asegurar que la configuración siempre se guarde
            }

            $datos = [
                'mostrarBotonMapa' => (bool)$config->mostrar_mapa_3d,
                'mostrarBotonGPS' => (bool)$config->mostrar_mapa_gps,
                'mostrarBotonRecorridos' => (bool)$config->mostrar_recorridos,
            ];

            return response()->json([
                'message' => 'Configuración de visibilidad de módulos guardada exitosamente.',
                'configuracion' => $datos,
                'config' => $datos,
                'mostrarBotonMapa' => (bool)$config->mostrar_mapa_3d,
                'mostrarBotonGPS' => (bool)$config->mostrar_mapa_gps,
                'mostrarBotonRecorridos' => (bool)$config->mostrar_recorridos,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al guardar la configuración: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Registrar telemetría de carga de Unity WebGL
     */
    public function registrarCargaUnity(Request $request): JsonResponse
    {
        try {
            $tiempo = floatval($request->input('tiempo_carga_segundos', 0));
            $nombreUsuario = $request->input('nombre_usuario', 'Usuario Anónimo');
            $idUsuario = $request->input('id_usuario');
            if (empty($idUsuario)) {
                $idUsuario = null;
            } else {
                $idUsuario = (string)$idUsuario;
            }

            $tipoConexion = $request->input('tipo_conexion', 'Desconocido');
            $operador = $request->input('operador');
            $modeloDispositivo = $request->input('modelo_dispositivo', 'Dispositivo Móvil / Web');
            
            // Detectar IP real del cliente detrás de proxies de Render
            $ip = $request->header('X-Forwarded-For') 
                ? trim(explode(',', $request->header('X-Forwarded-For'))[0]) 
                : ($request->ip() ?: '127.0.0.1');
            $userAgent = $request->userAgent() ?: 'Navegador Web';

            // Si el operador no fue detectado por el cliente, resolver por IP
            if (empty($operador) || strtolower($operador) === 'desconocido' || strtolower($operador) === 'unknown') {
                $operador = $this->resolverOperadorPorIP($ip, $tipoConexion);
            }

            $telemetria = TelemetriaCargaUnity::create([
                'id_usuario' => $idUsuario,
                'nombre_usuario' => $nombreUsuario,
                'tiempo_carga_segundos' => $tiempo,
                'tipo_conexion' => $tipoConexion,
                'operador' => $operador,
                'modelo_dispositivo' => $modeloDispositivo,
                'ip_origen' => $ip,
                'user_agent' => $userAgent,
            ]);

            return response()->json([
                'message' => 'Telemetría de carga registrada exitosamente.',
                'telemetria' => $telemetria,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al registrar telemetría: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Resuelve de forma inteligente el operador móvil o ISP colombiano según la IP
     */
    private function resolverOperadorPorIP(?string $ip, string $tipoConexion): string
    {
        $ip = $ip ?: '127.0.0.1';
        // En conexiones locales
        if (in_array($ip, ['127.0.0.1', '::1']) || str_starts_with($ip, '192.168.') || str_starts_with($ip, '10.')) {
            return str_contains(strtolower($tipoConexion), 'datos') ? 'Tigo / Datos Móviles' : 'Red Local / WiFi';
        }

        try {
            // Consulta rápida a ip-api.com con timeout corto (1.2 segundos) para no demorar la respuesta
            $resp = Http::timeout(1.2)->get("http://ip-api.com/json/{$ip}?fields=isp,org,as,mobile");
            if ($resp->successful()) {
                $data = $resp->json();
                $isp = strtolower(($data['isp'] ?? '') . ' ' . ($data['org'] ?? '') . ' ' . ($data['as'] ?? ''));

                if (str_contains($isp, 'colombia movil') || str_contains($isp, 'tigo') || str_contains($isp, 'millicom')) {
                    return 'Tigo';
                } elseif (str_contains($isp, 'comcel') || str_contains($isp, 'claro') || str_contains($isp, 'telmex')) {
                    return 'Claro';
                } elseif (str_contains($isp, 'telefónica') || str_contains($isp, 'telefonica') || str_contains($isp, 'movistar') || str_contains($isp, 'colombia telecomunicaciones')) {
                    return 'Movistar';
                } elseif (str_contains($isp, 'wom') || str_contains($isp, 'partners telecom')) {
                    return 'WOM';
                } elseif (str_contains($isp, 'etb')) {
                    return 'ETB';
                } elseif (!empty($data['isp'])) {
                    return $data['isp'];
                }
            }
        } catch (\Exception $e) {
            // Silencioso en caso de timeout
        }

        return str_contains(strtolower($tipoConexion), 'datos') ? 'Datos Móviles (SIM)' : 'WiFi';
    }

    /**
     * Obtener estadísticas completas de telemetría y rendimiento de carga de Unity
     */
    public function obtenerTelemetriaDashboard(Request $request): JsonResponse
    {
        try {
            $query = TelemetriaCargaUnity::orderBy('id_telemetria', 'desc');

            $registros = $query->limit(200)->get();
            $totalRegistros = TelemetriaCargaUnity::count();

            // Peor tiempo de carga (Mayor / Más lento)
            $peorCarga = TelemetriaCargaUnity::orderBy('tiempo_carga_segundos', 'desc')->first();

            // Mejor tiempo de carga (Menor / Más rápido)
            $mejorCarga = TelemetriaCargaUnity::where('tiempo_carga_segundos', '>', 0.2)
                ->orderBy('tiempo_carga_segundos', 'asc')
                ->first();

            // Promedio General
            $promedioGeneral = $totalRegistros > 0 ? round(TelemetriaCargaUnity::avg('tiempo_carga_segundos'), 2) : 0;

            // Promedios por Tipo de Conexión
            $promediosConexion = TelemetriaCargaUnity::select('tipo_conexion', DB::raw('ROUND(AVG(tiempo_carga_segundos), 2) as promedio_segundos'), DB::raw('COUNT(*) as total'))
                ->whereNotNull('tipo_conexion')
                ->groupBy('tipo_conexion')
                ->get();

            // Promedios por Operador
            $promediosOperador = TelemetriaCargaUnity::select('operador', DB::raw('ROUND(AVG(tiempo_carga_segundos), 2) as promedio_segundos'), DB::raw('COUNT(*) as total'))
                ->whereNotNull('operador')
                ->groupBy('operador')
                ->orderBy('total', 'desc')
                ->get();

            return response()->json([
                'registros' => $registros,
                'estadisticas' => [
                    'total_cargas' => $totalRegistros,
                    'promedio_general' => $promedioGeneral,
                    'peor_carga' => $peorCarga,
                    'mejor_carga' => $mejorCarga,
                    'promedios_conexion' => $promediosConexion,
                    'promedios_operador' => $promediosOperador,
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al obtener telemetría: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Obtener lista de tablas, registros aproximados/exactos y peso en bytes para mantenimiento
     */
    public function obtenerTablasBaseDatos(Request $request): JsonResponse
    {
        try {
            $tablesInfo = DB::select("
                SELECT 
                    table_name AS name,
                    table_rows AS approx_rows,
                    COALESCE(data_length + index_length, 0) AS total_bytes,
                    COALESCE(data_length, 0) AS data_bytes,
                    COALESCE(index_length, 0) AS index_bytes,
                    create_time,
                    update_time
                FROM information_schema.tables 
                WHERE table_schema = DATABASE()
                ORDER BY table_name ASC
            ");

            $protectedTables = ['migrations', 'tb_admins'];

            $categorias = [
                'tb_admins' => 'Seguridad',
                'migrations' => 'Sistema',
                'tb_carreras' => 'Maestros',
                'tb_documentos' => 'Maestros',
                'tb_facultades' => 'Maestros',
                'tb_semestre' => 'Maestros',
                'tb_tipo_usuario' => 'Maestros',
                'tb_configuracion_modulos' => 'Configuración',
                'tb_usuario_general' => 'Usuarios',
                'tb_estudiante' => 'Usuarios',
                'tb_verificaciones_rol' => 'Seguridad',
                'tb_testers' => 'Seguridad',
                'tb_inicio_sesion' => 'Registros / Auditoría',
                'tb_lugares_recorridos' => 'Actividad',
                'tb_reportes_mapa' => 'Soporte',
                'tb_encuestas' => 'Encuestas',
                'tb_respuestas_encuesta' => 'Encuestas',
                'tb_notificaciones' => 'Avisos',
                'tb_telemetria_cargas_unity' => 'Telemetría',
                'tb_admin_auditoria' => 'Registros / Auditoría',
                'tb_admin_sesiones' => 'Registros / Auditoría',
            ];

            $resultadoTablas = [];
            $totalRegistros = 0;
            $totalBytes = 0;

            foreach ($tablesInfo as $tbl) {
                $nombre = $tbl->name;
                $esProtegida = in_array(strtolower($nombre), $protectedTables);

                try {
                    $exactRows = DB::table($nombre)->count();
                } catch (\Throwable $e) {
                    $exactRows = (int)$tbl->approx_rows;
                }

                $bytes = (int)$tbl->total_bytes;
                $totalRegistros += $exactRows;
                $totalBytes += $bytes;

                $resultadoTablas[] = [
                    'name' => $nombre,
                    'rows' => $exactRows,
                    'bytes' => $bytes,
                    'categoria' => $categorias[$nombre] ?? 'General',
                    'can_truncate' => !$esProtegida,
                    'is_protected' => $esProtegida,
                    'create_time' => $tbl->create_time,
                    'update_time' => $tbl->update_time,
                ];
            }

            return response()->json([
                'tablas' => $resultadoTablas,
                'resumen' => [
                    'total_tablas' => count($resultadoTablas),
                    'total_registros' => $totalRegistros,
                    'total_bytes' => $totalBytes,
                    'database_name' => DB::getDatabaseName(),
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al obtener información de tablas: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generar y descargar respaldo SQL de toda la base de datos o tablas seleccionadas
     */
    public function generarBackupBaseDatos(Request $request)
    {
        try {
            $adminUsername = $request->input('admin_username', 'admin@Unimap');
            $tablesParam = $request->input('tables');

            // Obtener tablas válidas existentes en el esquema
            $existingTables = collect(DB::select("
                SELECT table_name 
                FROM information_schema.tables 
                WHERE table_schema = DATABASE()
            "))->pluck('table_name')->all();

            $tablesToBackup = [];
            if (!empty($tablesParam)) {
                if (is_string($tablesParam)) {
                    if (strtolower($tablesParam) === 'all') {
                        $tablesToBackup = $existingTables;
                    } else {
                        $parsed = array_map('trim', explode(',', $tablesParam));
                        $tablesToBackup = array_values(array_intersect($existingTables, $parsed));
                    }
                } elseif (is_array($tablesParam)) {
                    $tablesToBackup = array_values(array_intersect($existingTables, $tablesParam));
                }
            }

            if (empty($tablesToBackup)) {
                $tablesToBackup = $existingTables;
            }

            // Preparar salida SQL
            $dbName = DB::getDatabaseName();
            $fechaHora = now()->toDateTimeString();
            $pdo = DB::connection()->getPdo();

            $sql = "-- ==============================================================\n";
            $sql .= "-- UniMap 3D - Sistema de Respaldo de Base de Datos\n";
            $sql .= "-- Base de datos: {$dbName}\n";
            $sql .= "-- Generado por: {$adminUsername}\n";
            $sql .= "-- Fecha y hora: {$fechaHora}\n";
            $sql .= "-- Tablas incluidas: " . implode(', ', $tablesToBackup) . "\n";
            $sql .= "-- ==============================================================\n\n";
            $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n";
            $sql .= "SET NAMES utf8mb4;\n\n";

            foreach ($tablesToBackup as $table) {
                $sql .= "-- -------------------------------------------------------------\n";
                $sql .= "-- Estructura y datos para la tabla `{$table}`\n";
                $sql .= "-- -------------------------------------------------------------\n";
                $sql .= "DROP TABLE IF EXISTS `{$table}`;\n";

                // SHOW CREATE TABLE
                $createRow = DB::select("SHOW CREATE TABLE `{$table}`");
                if (!empty($createRow)) {
                    $createTableSql = $createRow[0]->{'Create Table'};
                    $sql .= $createTableSql . ";\n\n";
                }

                // Obtener datos
                $rows = DB::table($table)->get();
                if ($rows->count() > 0) {
                    $chunks = $rows->chunk(200);
                    foreach ($chunks as $chunk) {
                        $insertValues = [];
                        foreach ($chunk as $row) {
                            $rowArray = (array)$row;
                            $values = [];
                            foreach ($rowArray as $col => $val) {
                                if (is_null($val)) {
                                    $values[] = "NULL";
                                } elseif (is_numeric($val) && !is_string($val)) {
                                    $values[] = $val;
                                } else {
                                    $values[] = $pdo->quote((string)$val);
                                }
                            }
                            $insertValues[] = "(" . implode(', ', $values) . ")";
                        }

                        $firstRow = (array)$chunk->first();
                        $colNames = array_map(function ($col) {
                            return "`" . str_replace("`", "``", $col) . "`";
                        }, array_keys($firstRow));

                        $sql .= "INSERT INTO `{$table}` (" . implode(', ', $colNames) . ") VALUES\n";
                        $sql .= implode(",\n", $insertValues) . ";\n";
                    }
                    $sql .= "\n";
                }
            }

            $sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";
            $sql .= "-- =================== FIN DEL RESPALDO =======================\n";

            // Auditoría
            $admin = Admin::where('username', $adminUsername)->first();
            AdminAuditoria::create([
                'id_admin' => $admin ? $admin->id_admin : null,
                'admin_username' => $adminUsername,
                'tipo_accion' => 'BACKUP_DATABASE',
                'modulo' => 'Base de Datos',
                'descripcion' => "Respaldo generado para " . (count($tablesToBackup) === count($existingTables) ? "toda la base de datos (" . count($existingTables) . " tablas)" : count($tablesToBackup) . " tabla(s): " . implode(', ', $tablesToBackup)),
                'detalles_json' => [
                    'tablas' => $tablesToBackup,
                    'total_tablas' => count($tablesToBackup),
                    'tamano_bytes' => strlen($sql),
                ],
                'ip_origen' => $request->ip(),
                'fecha_accion' => now(),
            ]);

            $nombreArchivo = 'unimap_backup_' . (count($tablesToBackup) === 1 ? $tablesToBackup[0] . '_' : 'full_') . date('Ymd_His') . '.sql';

            return response($sql, 200, [
                'Content-Type' => 'application/sql; charset=utf-8',
                'Content-Disposition' => "attachment; filename=\"{$nombreArchivo}\"",
                'Access-Control-Expose-Headers' => 'Content-Disposition',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al generar el respaldo SQL: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Formatear / vaciar (TRUNCATE) una tabla de la base de datos de forma segura
     */
    public function formatearTablaBaseDatos(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'table' => 'required|string',
            'confirm_name' => 'required|string',
            'admin_username' => 'required|string',
        ], [
            'table.required' => 'El nombre de la tabla es obligatorio.',
            'confirm_name.required' => 'Debe escribir el nombre de la tabla para confirmar el formateo.',
            'admin_username.required' => 'El usuario administrador es obligatorio.',
        ]);

        $table = trim($validated['table']);
        $confirmName = trim($validated['confirm_name']);
        $adminUsername = $validated['admin_username'];

        if ($table !== $confirmName) {
            return response()->json([
                'message' => "El texto de confirmación ('{$confirmName}') no coincide exactamente con el nombre de la tabla ('{$table}').",
            ], 422);
        }

        // Tablas absolutamente protegidas contra truncar
        $protectedTables = ['migrations', 'tb_admins'];
        if (in_array(strtolower($table), $protectedTables)) {
            return response()->json([
                'message' => "La tabla '{$table}' es crítica para el sistema y se encuentra protegida contra formateo.",
            ], 403);
        }

        // Verificar que la tabla exista en DATABASE()
        $existe = DB::select("
            SELECT table_name 
            FROM information_schema.tables 
            WHERE table_schema = DATABASE() AND table_name = ?
        ", [$table]);

        if (empty($existe)) {
            return response()->json([
                'message' => "La tabla '{$table}' no existe en la base de datos.",
            ], 404);
        }

        try {
            $totalAntes = DB::table($table)->count();

            // Ejecutar TRUNCATE con llaves foráneas desactivadas temporalmente
            DB::statement('SET FOREIGN_KEY_CHECKS = 0;');
            DB::statement("TRUNCATE TABLE `{$table}`;");
            DB::statement('SET FOREIGN_KEY_CHECKS = 1;');

            // Limpiar caché administrativa
            Cache::flush();

            // Auditoría
            $admin = Admin::where('username', $adminUsername)->first();
            AdminAuditoria::create([
                'id_admin' => $admin ? $admin->id_admin : null,
                'admin_username' => $adminUsername,
                'tipo_accion' => 'FORMATEAR_TABLA',
                'modulo' => 'Base de Datos',
                'descripcion' => "Formateo/vaciado de la tabla '{$table}'. Se eliminaron {$totalAntes} registros.",
                'detalles_json' => [
                    'tabla' => $table,
                    'registros_eliminados' => $totalAntes,
                ],
                'ip_origen' => $request->ip(),
                'fecha_accion' => now(),
            ]);

            return response()->json([
                'message' => "La tabla '{$table}' ha sido formateada exitosamente. Se eliminaron {$totalAntes} registros.",
                'table' => $table,
                'registros_eliminados' => $totalAntes,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => "Error al formatear la tabla '{$table}': " . $e->getMessage(),
            ], 500);
        }
    }

    // ==========================================
    // GESTIÓN DE PERSONAL ADMINISTRATIVO (EXCEL / SOLICITUDES)
    // ==========================================

    /**
     * Cargar archivo Excel (.xlsx) o CSV con la nómina autorizada de administrativos
     */
    public function cargarExcelAdministrativos(Request $request): JsonResponse
    {
        $request->validate([
            'archivo' => 'required|file|max:10240',
            'admin_username' => 'nullable|string',
        ], [
            'archivo.required' => 'Debe adjuntar un archivo de Excel o CSV.',
            'archivo.max' => 'El archivo no debe exceder 10 MB.',
        ]);

        $file = $request->file('archivo');
        $extension = strtolower($file->getClientOriginalExtension());
        $realPath = $file->getRealPath();

        if (!in_array($extension, ['xlsx', 'csv', 'txt'])) {
            return response()->json([
                'message' => 'Formato no compatible. Por favor suba un archivo con extensión .xlsx o .csv.',
            ], 422);
        }

        $filas = [];

        try {
            if ($extension === 'xlsx') {
                $scriptPath = base_path('app/Helpers/parse_excel.py');
                $cmd = "python3 " . escapeshellarg($scriptPath) . " " . escapeshellarg($realPath);
                $output = shell_exec($cmd);
                if (empty($output)) {
                    return response()->json(['message' => 'No se pudo leer el archivo Excel o está vacío.'], 422);
                }
                $filas = json_decode($output, true);
                if (!is_array($filas)) {
                    return response()->json(['message' => 'Error al procesar el archivo Excel: estructura JSON inválida.'], 422);
                }
            } else {
                // Lectura CSV nativa
                if (($handle = fopen($realPath, 'r')) !== false) {
                    $rawHeaders = fgetcsv($handle, 2000, ',');
                    if (!$rawHeaders || count($rawHeaders) === 1) {
                        rewind($handle);
                        $rawHeaders = fgetcsv($handle, 2000, ';'); // Intentar con punto y coma
                    }

                    $headers = array_map(function ($h) {
                        $s = mb_strtolower(trim($h), 'UTF-8');
                        $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
                        $s = preg_replace('/[^a-z0-9]/', '_', $s);
                        return trim(preg_replace('/_+/', '_', $s), '_');
                    }, $rawHeaders ?? []);

                    $delimitador = (strpos(file_get_contents($realPath, false, null, 0, 500), ';') !== false) ? ';' : ',';
                    rewind($handle);
                    fgetcsv($handle, 2000, $delimitador); // Saltar cabecera

                    while (($row = fgetcsv($handle, 2000, $delimitador)) !== false) {
                        if (!array_filter($row)) continue;
                        $item = [];
                        foreach ($headers as $idx => $key) {
                            if (!empty($key)) {
                                $item[$key] = isset($row[$idx]) ? trim($row[$idx]) : '';
                            }
                        }
                        $filas[] = $item;
                    }
                    fclose($handle);
                }
            }

            if (empty($filas)) {
                return response()->json(['message' => 'El archivo no contiene filas de datos para procesar.'], 422);
            }

            $guardados = 0;
            $actualizados = 0;

            foreach ($filas as $fila) {
                // Mapeo flexible de columnas
                $documento = $fila['numero_documento'] ?? $fila['documento'] ?? $fila['cedula'] ?? $fila['cc'] ?? null;
                $nombres = $fila['nombres'] ?? $fila['nombre'] ?? null;
                $apellidos = $fila['apellidos'] ?? $fila['apellido'] ?? '';
                $cargo = $fila['cargo'] ?? $fila['puesto'] ?? 'Funcionario Administrativo';
                $dependencia = $fila['dependencia'] ?? $fila['oficina'] ?? $fila['area'] ?? $fila['departamento'] ?? 'Administración Central';
                $correo = $fila['correo_institucional'] ?? $fila['correo'] ?? $fila['email'] ?? null;
                $extensionTel = $fila['telefono_extension'] ?? $fila['extension'] ?? $fila['telefono'] ?? null;

                if (empty($documento) || empty($nombres)) {
                    continue; // Saltar filas sin datos esenciales
                }

                $docLimpio = trim((string)$documento);

                $existe = NominaAdministrativo::where('numero_documento', $docLimpio)->first();

                NominaAdministrativo::updateOrCreate(
                    ['numero_documento' => $docLimpio],
                    [
                        'nombres' => trim($nombres),
                        'apellidos' => trim($apellidos),
                        'cargo' => trim($cargo),
                        'dependencia' => trim($dependencia),
                        'correo_institucional' => !empty($correo) ? strtolower(trim($correo)) : null,
                        'telefono_extension' => !empty($extensionTel) ? trim($extensionTel) : null,
                        'fecha_cargue' => now(),
                    ]
                );

                if ($existe) {
                    $actualizados++;
                } else {
                    $guardados++;
                }
            }

            $adminUsername = $request->input('admin_username', 'admin');
            $admin = Admin::where('username', $adminUsername)->first();
            AdminAuditoria::create([
                'id_admin' => $admin ? $admin->id_admin : null,
                'admin_username' => $adminUsername,
                'tipo_accion' => 'CARGUE_EXCEL_ADMINISTRATIVOS',
                'modulo' => 'Personal Administrativo',
                'descripcion' => "Cargue de nómina de administrativos. Registrados: {$guardados}, Actualizados: {$actualizados}.",
                'detalles_json' => [
                    'archivo' => $file->getClientOriginalName(),
                    'nuevos' => $guardados,
                    'actualizados' => $actualizados,
                    'total_procesados' => count($filas),
                ],
                'ip_origen' => $request->ip(),
                'fecha_accion' => now(),
            ]);

            return response()->json([
                'message' => "Archivo procesado exitosamente. Se agregaron {$guardados} funcionarios nuevos y se actualizaron {$actualizados}.",
                'nuevos' => $guardados,
                'actualizados' => $actualizados,
                'total_filas' => count($filas),
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Ocurrió un error al procesar el archivo: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Obtener lista de nómina cargada, solicitudes pendientes y verificación cruzada
     */
    public function obtenerDatosAdministrativos(): JsonResponse
    {
        $nomina = NominaAdministrativo::orderBy('id_nomina', 'desc')->get();
        $solicitudes = SolicitudAdministrativo::orderBy('id_solicitud', 'desc')->get();

        // Cruzar cada solicitud con la nómina para facilitar la aprobación
        $solicitudesEnriquecidas = $solicitudes->map(function ($sol) use ($nomina) {
            $solArray = $sol->toArray();
            
            // Buscar coincidencia en nómina por número de documento
            $coincidencia = $nomina->first(function ($nom) use ($sol) {
                return (string)trim($nom->numero_documento) === (string)trim($sol->numero_documento);
            });

            if ($coincidencia) {
                $solArray['coincide_nomina'] = true;
                $solArray['datos_nomina'] = [
                    'id_nomina' => $coincidencia->id_nomina,
                    'nombres' => $coincidencia->nombres,
                    'apellidos' => $coincidencia->apellidos,
                    'cargo' => $coincidencia->cargo,
                    'dependencia' => $coincidencia->dependencia,
                    'correo_institucional' => $coincidencia->correo_institucional,
                    'telefono_extension' => $coincidencia->telefono_extension,
                    'estado' => $coincidencia->estado,
                ];

                // Comprobar similitud de nombres
                $nomCompletoSol = mb_strtolower(trim("{$sol->nombres} {$sol->apellidos}"), 'UTF-8');
                $nomCompletoNom = mb_strtolower(trim("{$coincidencia->nombres} {$coincidencia->apellidos}"), 'UTF-8');
                similar_text($nomCompletoSol, $nomCompletoNom, $porcentaje);
                $solArray['similitud_nombre'] = round($porcentaje, 1);
            } else {
                $solArray['coincide_nomina'] = false;
                $solArray['datos_nomina'] = null;
                $solArray['similitud_nombre'] = 0;
            }

            return $solArray;
        });

        // Contar funcionarios activos vinculados en tb_administrativo
        $totalActivos = Administrativo::count();

        return response()->json([
            'nomina' => $nomina,
            'solicitudes' => $solicitudesEnriquecidas,
            'metricas' => [
                'total_nomina' => $nomina->count(),
                'total_solicitudes_pendientes' => $solicitudes->where('estado', 'pendiente')->count(),
                'total_activos' => $totalActivos,
            ]
        ], 200);
    }

    /**
     * Aprobar solicitud de cambio a Administrativo
     */
    public function aprobarSolicitudAdministrativo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_solicitud' => 'required|integer|exists:tb_solicitudes_administrativo,id_solicitud',
            'admin_username' => 'nullable|string',
            'cargo' => 'nullable|string|max:150',
            'dependencia' => 'nullable|string|max:150',
            'correo_institucional' => 'nullable|string|max:150',
            'telefono_extension' => 'nullable|string|max:50',
        ]);

        $solicitud = SolicitudAdministrativo::findOrFail($validated['id_solicitud']);
        $usuario = UsuarioGeneral::where('id_usuario', $solicitud->id_usuario)->first();

        if (!$usuario) {
            return response()->json(['message' => 'El usuario solicitante no existe.'], 404);
        }

        // Buscar coincidencia en nómina si no se proveyeron datos manuales
        $nomina = NominaAdministrativo::where('numero_documento', $solicitud->numero_documento)->first();

        $cargo = $validated['cargo'] ?? $nomina?->cargo ?? 'Funcionario Administrativo';
        $dependencia = $validated['dependencia'] ?? $nomina?->dependencia ?? 'Administración Central';
        $correo = $validated['correo_institucional'] ?? $nomina?->correo_institucional ?? $solicitud->correo_solicitante ?? $usuario->correo_institucional;
        $extension = $validated['telefono_extension'] ?? $nomina?->telefono_extension ?? null;

        // 1. Cambiar rol en tb_usuario_general a 3 (Administrativo)
        $usuario->tipo_usuario = 3;
        if (!empty($correo)) {
            $usuario->correo_institucional = $correo;
        }
        $usuario->save();

        // 2. Crear o actualizar en tb_administrativo
        $administrativo = Administrativo::updateOrCreate(
            ['id_usuario' => $usuario->id_usuario],
            [
                'cargo' => $cargo,
                'dependencia' => $dependencia,
                'correo_institucional' => $correo,
                'telefono_extension' => $extension,
                'fecha_registro' => now(),
            ]
        );

        // 3. Marcar solicitud como aprobada
        $adminUsername = $validated['admin_username'] ?? 'admin';
        $solicitud->estado = 'aprobada';
        $solicitud->revisado_por = $adminUsername;
        $solicitud->fecha_resolucion = now();
        $solicitud->save();

        // 4. Actualizar estado en nómina a 'vinculado'
        if ($nomina) {
            $nomina->estado = 'vinculado';
            $nomina->save();
        }

        // 5. Registrar auditoría
        $admin = Admin::where('username', $adminUsername)->first();
        AdminAuditoria::create([
            'id_admin' => $admin ? $admin->id_admin : null,
            'admin_username' => $adminUsername,
            'tipo_accion' => 'APROBAR_ROL_ADMINISTRATIVO',
            'modulo' => 'Personal Administrativo',
            'descripcion' => "Aprobación de rol Administrativo para {$usuario->nombres} {$usuario->apellidos} (CC {$usuario->numero_documento}) con cargo '{$cargo}'.",
            'detalles_json' => [
                'id_usuario' => $usuario->id_usuario,
                'numero_documento' => $usuario->numero_documento,
                'cargo' => $cargo,
                'dependencia' => $dependencia,
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        Cache::flush();

        return response()->json([
            'message' => "Rol de Administrativo asignado exitosamente a {$usuario->nombres} {$usuario->apellidos}.",
            'administrativo' => $administrativo,
        ], 200);
    }

    /**
     * Rechazar solicitud de cambio a Administrativo
     */
    public function rechazarSolicitudAdministrativo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_solicitud' => 'required|integer|exists:tb_solicitudes_administrativo,id_solicitud',
            'motivo_rechazo' => 'nullable|string|max:500',
            'admin_username' => 'nullable|string',
        ]);

        $solicitud = SolicitudAdministrativo::findOrFail($validated['id_solicitud']);
        $adminUsername = $validated['admin_username'] ?? 'admin';

        $solicitud->estado = 'rechazada';
        $solicitud->motivo_rechazo = $validated['motivo_rechazo'] ?? 'Los datos no concuerdan con la nómina oficial institucional.';
        $solicitud->revisado_por = $adminUsername;
        $solicitud->fecha_resolucion = now();
        $solicitud->save();

        $admin = Admin::where('username', $adminUsername)->first();
        AdminAuditoria::create([
            'id_admin' => $admin ? $admin->id_admin : null,
            'admin_username' => $adminUsername,
            'tipo_accion' => 'RECHAZAR_ROL_ADMINISTRATIVO',
            'modulo' => 'Personal Administrativo',
            'descripcion' => "Rechazo de solicitud de rol Administrativo para documento {$solicitud->numero_documento}. Motivo: {$solicitud->motivo_rechazo}",
            'detalles_json' => [
                'id_solicitud' => $solicitud->id_solicitud,
                'numero_documento' => $solicitud->numero_documento,
                'motivo' => $solicitud->motivo_rechazo,
            ],
            'ip_origen' => $request->ip(),
            'fecha_accion' => now(),
        ]);

        return response()->json([
            'message' => 'Solicitud rechazada.',
            'solicitud' => $solicitud,
        ], 200);
    }

    /**
     * Eliminar un registro individual de la nómina
     */
    public function eliminarNominaAdministrativo($id): JsonResponse
    {
        $nomina = NominaAdministrativo::find($id);
        if (!$nomina) {
            return response()->json(['message' => 'Registro no encontrado.'], 404);
        }

        $nomina->delete();
        return response()->json(['message' => 'Funcionario eliminado de la nómina.'], 200);
    }

    /**
     * Vaciar toda la nómina de funcionarios
     */
    public function limpiarNominaAdministrativos(Request $request): JsonResponse
    {
        NominaAdministrativo::truncate();
        return response()->json(['message' => 'Nómina de administrativos vaciada con éxito.'], 200);
    }
}

