<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use App\Models\UsuarioGeneral;
use App\Models\InicioSesion;
use App\Models\LugarRecorrido;
use App\Models\ReporteMapa;
use App\Models\VerificacionRol;
use App\Models\Estudiante;
use App\Models\Carrera;
use App\Models\Semestre;
use App\Models\Administrativo;
use App\Models\NominaAdministrativo;
use App\Models\SolicitudAdministrativo;
use App\Models\Notificacion;
use App\Models\Encuesta;
use App\Models\RespuestaEncuesta;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class UsuarioGeneralController extends Controller
{
    // Método para registrar usuario nuevo
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(
            [
                'nombres' => 'required|string|max:100',
                'apellidos' => 'required|string|max:100',
                'tipo_documento' => 'required|integer|exists:tb_documentos,id_documento',
                'numero_documento' => 'required|numeric|digits_between:8,10|unique:tb_usuario_general,numero_documento',
            ],
            [
                'numero_documento.digits_between' => 'El documento debe tener entre 8 y 10 dígitos.',
                'numero_documento.unique' => 'Este número ya está registrado.',
                'tipo_documento.exists' => 'Este tipo de documento no es válido.',
            ]
        );

        // Generar un id_usuario: prefijo 'unimap' + 10 caracteres alfanuméricos (números y letras)
        do {
            $idUsuario = 'unimap' . strtoupper(Str::random(10));
        } while (UsuarioGeneral::where('id_usuario', $idUsuario)->exists());

        $usuario = UsuarioGeneral::create([
            'id_usuario' => $idUsuario,
            'nombres' => $validated['nombres'],
            'apellidos' => $validated['apellidos'],
            'tipo_documento' => $validated['tipo_documento'],
            'numero_documento' => $validated['numero_documento'],
            'tipo_usuario' => 1,
            'fecha_sys' => now(),
        ]);

        return response()->json([
            'mensaje' => 'Usuario registrado exitosamente',
            'usuario' => $usuario,
        ], 201);
    }

    /**
     * Helper para verificar y revertir a rol General si expiró el plazo de 1 semana para estudiantes de 1er semestre
     */
    private function verificarYRevertirPlazoPrimerSemestre($usuario): void
    {
        if (!$usuario || !$usuario->fecha_limite_primer_semestre) {
            return;
        }

        // Si la fecha límite de gracia de 1 semana ya expiró
        if (now()->gt($usuario->fecha_limite_primer_semestre)) {
            $usuario->tipo_usuario = 1;
            $usuario->fecha_limite_primer_semestre = null;
            $usuario->save();

            // Eliminar registro provisional de estudiante
            Estudiante::where('id_usuario', $usuario->id_usuario)->delete();

            // Invalidar solicitudes pendientes de verificación
            VerificacionRol::where('id_usuario', $usuario->id_usuario)
                ->where('utilizado', 0)
                ->update(['utilizado' => 1]);

            Log::info("Plazo de 1er semestre vencido para usuario {$usuario->id_usuario}. Revertido automáticamente a rol General.");
        }
    }

    // Método para iniciar sesión con registro en tb_inicio_sesion
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'numero_documento' => 'required',
        ], [
            'numero_documento.required' => 'Por favor ingrese su número de documento',
        ]);

        $usuario = UsuarioGeneral::where('numero_documento', $request->numero_documento)->first();

        if (!$usuario) {
            return response()->json([
                'mensaje' => 'El número de documento no se encuentra registrado.',
            ], 404);
        }

        // Verificar si su plazo de gracia de 1er semestre caducó
        $this->verificarYRevertirPlazoPrimerSemestre($usuario);
        $usuario->refresh();

        // Registrar automáticamente el inicio de sesión en tb_inicio_sesion
        InicioSesion::create([
            'id_usuario' => $usuario->id_usuario,
            'ip_acceso' => $request->ip(),
            'dispositivo' => substr($request->userAgent() ?? 'Navegador Web', 0, 255),
            'fecha_ingreso' => now(),
        ]);

        return response()->json([
            'mensaje' => 'Bienvenido ' . $usuario->nombres,
            'usuario' => $this->formatearUsuarioConDatos($usuario),
        ], 200);
    }

    /**
     * Helper para enriquecer usuario con datos académicos de tb_estudiante si aplica
     */
    private function formatearUsuarioConDatos($usuario)
    {
        if (!$usuario) return null;

        $datos = $usuario->toArray();

        $estudiante = Estudiante::with(['carrera', 'semestre'])
            ->where('id_usuario', $usuario->id_usuario)
            ->first();

        if ($estudiante) {
            $datos['nombre_carrera'] = $estudiante->carrera?->carrera ?? null;
            $datos['nombre_semestre'] = $estudiante->semestre?->semestre ?? null;
            $datos['id_carrera'] = $estudiante->id_carrera;
            $datos['id_semestre'] = $estudiante->id_semestre;
            if (empty($datos['correo_institucional']) && !empty($estudiante->correo_institucional)) {
                $datos['correo_institucional'] = $estudiante->correo_institucional;
            }
        } else {
            $datos['nombre_carrera'] = null;
            $datos['nombre_semestre'] = null;
        }

        $administrativo = Administrativo::where('id_usuario', $usuario->id_usuario)->first();
        if ($administrativo) {
            $datos['cargo'] = $administrativo->cargo;
            $datos['dependencia'] = $administrativo->dependencia;
            $datos['telefono_extension'] = $administrativo->telefono_extension;
            if (empty($datos['correo_institucional']) && !empty($administrativo->correo_institucional)) {
                $datos['correo_institucional'] = $administrativo->correo_institucional;
            }
        } else {
            $datos['cargo'] = null;
            $datos['dependencia'] = null;
            $datos['telefono_extension'] = null;
        }

        if ((int)$usuario->tipo_usuario === 2) {
            $datos['nombre_tipo'] = 'Estudiante';
        } elseif ((int)$usuario->tipo_usuario === 3) {
            $datos['nombre_tipo'] = 'Administrativo';
        } else {
            $datos['nombre_tipo'] = 'General';
        }

        $datos['primer_semestre_usado'] = (bool)($usuario->primer_semestre_usado ?? false);
        $datos['fecha_limite_primer_semestre'] = $usuario->fecha_limite_primer_semestre ? $usuario->fecha_limite_primer_semestre->toIso8601String() : null;
        $datos['es_provisional_primer_semestre'] = !empty($usuario->fecha_limite_primer_semestre);

        return $datos;
    }

    // Método para obtener el perfil completo y actualizado del usuario
    public function obtenerPerfil($idUsuario): JsonResponse
    {
        $usuario = UsuarioGeneral::where('id_usuario', $idUsuario)->first();

        if (!$usuario) {
            return response()->json(['mensaje' => 'Usuario no encontrado.'], 404);
        }

        // Verificar si su plazo de gracia de 1er semestre caducó
        $this->verificarYRevertirPlazoPrimerSemestre($usuario);
        $usuario->refresh();

        return response()->json([
            'usuario' => $this->formatearUsuarioConDatos($usuario),
        ], 200);
    }

    // Método para registrar los lugares buscados para recorrer
    public function registrarRecorrido(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_usuario' => 'required|string|exists:tb_usuario_general,id_usuario',
            'lugar_mesh' => 'required|string|max:150',
            'origen_busqueda' => 'nullable|string|max:50',
        ]);

        $usuario = UsuarioGeneral::where('id_usuario', $validated['id_usuario'])->first();

        if ($usuario) {
            $this->verificarYRevertirPlazoPrimerSemestre($usuario);
            $usuario->refresh();
        }

        // RESTRICCIÓN: Para el usuario general (tipo_usuario = 1), no se permite registrar salones de clase
        if ($usuario && (int)$usuario->tipo_usuario === 1) {
            if (preg_match('/(salon|sal\xc3\xb3n|aula|laboratorio)/i', $validated['lugar_mesh'])) {
                return response()->json([
                    'mensaje' => 'Acceso restringido: Los usuarios generales solo pueden recorrer áreas de trámites y visita (Decanatura, Auditorio, Cafetería, Coliseo, Gimnasio, etc.).',
                ], 403);
            }
        }

        $recorrido = LugarRecorrido::create([
            'id_usuario' => $validated['id_usuario'],
            'lugar_mesh' => $validated['lugar_mesh'],
            'origen_busqueda' => $validated['origen_busqueda'] ?? 'buscador',
            'fecha_busqueda' => now(),
        ]);

        return response()->json([
            'mensaje' => 'Recorrido registrado con éxito',
            'recorrido' => $recorrido,
        ], 201);
    }

    // Método para actualizar los datos personales del usuario
    public function actualizarPerfil(Request $request, $idUsuario): JsonResponse
    {
        $usuario = UsuarioGeneral::where('id_usuario', $idUsuario)->first();

        if (!$usuario) {
            return response()->json(['mensaje' => 'Usuario no encontrado.'], 404);
        }

        $validated = $request->validate([
            'nombres' => 'required|string|max:100',
            'apellidos' => 'required|string|max:100',
            'numero_documento' => 'nullable|numeric|digits_between:8,10|unique:tb_usuario_general,numero_documento,' . $usuario->id_general . ',id_general',
            'tipo_documento' => 'nullable|integer|exists:tb_documentos,id_documento',
        ], [
            'nombres.required' => 'El campo nombres es obligatorio.',
            'apellidos.required' => 'El campo apellidos es obligatorio.',
            'numero_documento.unique' => 'Este número de documento ya está en uso por otro usuario.',
            'numero_documento.digits_between' => 'El documento debe tener entre 8 y 10 dígitos.',
            'tipo_documento.exists' => 'Tipo de documento no válido.',
        ]);

        $usuario->nombres = $validated['nombres'];
        $usuario->apellidos = $validated['apellidos'];
        if (isset($validated['numero_documento'])) {
            $usuario->numero_documento = $validated['numero_documento'];
        }
        if (isset($validated['tipo_documento'])) {
            $usuario->tipo_documento = $validated['tipo_documento'];
        }
        $usuario->save();

        return response()->json([
            'mensaje' => 'Tus datos han sido actualizados con éxito.',
            'usuario' => $this->formatearUsuarioConDatos($usuario),
        ], 200);
    }

    // Método para obtener estadísticas e historial personal del usuario
    public function estadisticasUsuario($idUsuario): JsonResponse
    {
        $usuario = UsuarioGeneral::where('id_usuario', $idUsuario)->first();

        if (!$usuario) {
            return response()->json(['mensaje' => 'Usuario no encontrado.'], 404);
        }

        $totalSesiones = InicioSesion::where('id_usuario', $idUsuario)->count();
        $totalRecorridos = LugarRecorrido::where('id_usuario', $idUsuario)->count();

        // Lugar más buscado por este usuario
        $lugarTop = LugarRecorrido::where('id_usuario', $idUsuario)
            ->selectRaw('lugar_mesh, COUNT(*) as cantidad')
            ->groupBy('lugar_mesh')
            ->orderBy('cantidad', 'desc')
            ->first();

        // Bloque más visitado por este usuario (compatible con PostgreSQL y MySQL)
        $bloqueTop = DB::table(function ($query) use ($idUsuario) {
            $query->from('tb_lugares_recorridos')
                ->where('id_usuario', $idUsuario)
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
                        ELSE 'Área de Trámites / Visita'
                    END AS bloque
                ");
        }, 'sub')
        ->select('bloque', DB::raw('COUNT(*) as cantidad'))
        ->groupBy('bloque')
        ->orderBy('cantidad', 'desc')
        ->first();

        // Últimas sesiones (hasta 15)
        $sesiones = InicioSesion::where('id_usuario', $idUsuario)
            ->orderBy('fecha_ingreso', 'desc')
            ->limit(15)
            ->get();

        // Últimos recorridos (hasta 15)
        $recorridos = LugarRecorrido::where('id_usuario', $idUsuario)
            ->orderBy('fecha_busqueda', 'desc')
            ->limit(15)
            ->get();

        return response()->json([
            'usuario' => $usuario,
            'metricas' => [
                'total_sesiones' => $totalSesiones,
                'total_recorridos' => $totalRecorridos,
                'lugar_mas_buscado' => $lugarTop ? $lugarTop->lugar_mesh : 'Sin recorridos',
                'veces_lugar_top' => $lugarTop ? (int)$lugarTop->cantidad : 0,
                'bloque_favorito' => $bloqueTop ? $bloqueTop->bloque : 'Sin visitas',
            ],
            'sesiones' => $sesiones,
            'recorridos' => $recorridos,
        ], 200);
    }

    // Método para registrar reportes de errores/bugs del mapa 3D
    public function registrarReporte(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_usuario' => 'required|string|exists:tb_usuario_general,id_usuario',
            'tipo_error' => 'required|string|max:100',
            'lugar_afectado' => 'nullable|string|max:150',
            'descripcion' => 'required|string',
        ], [
            'id_usuario.required' => 'El identificador de usuario es obligatorio.',
            'id_usuario.exists' => 'El usuario no existe.',
            'tipo_error.required' => 'Debe seleccionar un tipo de error.',
            'descripcion.required' => 'Debe ingresar una descripción del problema.',
        ]);

        $reporte = ReporteMapa::create([
            'id_usuario' => $validated['id_usuario'],
            'tipo_error' => $validated['tipo_error'],
            'lugar_afectado' => $validated['lugar_afectado'] ?? null,
            'descripcion' => $validated['descripcion'],
            'estado' => 'pendiente',
            'fecha_reporte' => now(),
        ]);

        return response()->json([
            'mensaje' => 'Reporte enviado con éxito. Nuestro equipo revisará el error.',
            'reporte' => $reporte,
        ], 201);
    }

    // Obtener catálogo de carreras y semestres para formulario de estudiante (cacheado 1 hora)
    public function obtenerDatosAcademicos(): JsonResponse
    {
        $datos = Cache::remember('datos_academicos', 3600, function () {
            return [
                'carreras' => Carrera::orderBy('carrera', 'asc')->get(),
                'semestres' => Semestre::orderBy('id_semestres', 'asc')->get(),
            ];
        });

        return response()->json($datos, 200);
    }

    // Método para solicitar cambio de rol a Estudiante mediante correo @itfip.edu.co (vigencia 1 semana si es 1er semestre, o 5 min si >= 2do semestre)
    public function solicitarCambioRol(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_usuario' => 'required|string|exists:tb_usuario_general,id_usuario',
            'correo_institucional' => [
                'required',
                'string',
                'email',
                'regex:/^[a-zA-Z0-9._%+-]+@(itfip|uniespinal)\.edu\.co$/i',
            ],
            'id_carrera' => 'required|integer|exists:tb_carreras,id_carrera',
            'id_semestre' => 'required|integer|exists:tb_semestre,id_semestres',
        ], [
            'id_usuario.required' => 'El identificador de usuario es obligatorio.',
            'id_usuario.exists' => 'El usuario no existe.',
            'correo_institucional.required' => 'El correo institucional es obligatorio.',
            'correo_institucional.email' => 'El formato del correo electrónico no es válido.',
            'correo_institucional.regex' => 'El correo debe ser institucional con terminación @itfip.edu.co o @uniespinal.edu.co',
            'id_carrera.required' => 'Debe seleccionar su programa académico / carrera.',
            'id_carrera.exists' => 'La carrera seleccionada no es válida.',
            'id_semestre.required' => 'Debe seleccionar su semestre actual.',
            'id_semestre.exists' => 'El semestre seleccionado no es válido.',
        ]);

        $usuario = UsuarioGeneral::where('id_usuario', $validated['id_usuario'])->first();

        // Verificar si el plazo provisional previo ya caducó
        $this->verificarYRevertirPlazoPrimerSemestre($usuario);
        $usuario->refresh();

        if ((int)$usuario->tipo_usuario === 2) {
            if ($usuario->fecha_limite_primer_semestre) {
                return response()->json([
                    'mensaje' => 'Ya cuentas con acceso provisional de 1 semana para estudiantes de primer semestre. Recuerda activar tu correo institucional y confirmar el enlace antes del ' . $usuario->fecha_limite_primer_semestre->format('d/m/Y H:i') . '.',
                    'provisional' => true,
                    'fecha_limite' => $usuario->fecha_limite_primer_semestre->toIso8601String(),
                ], 400);
            }
            return response()->json([
                'mensaje' => 'El usuario ya cuenta con el rol de Estudiante activo y verificado.',
            ], 400);
        }

        // Comprobar si el correo ya está verificado y asignado a otro usuario
        $correoOcupado = UsuarioGeneral::where('correo_institucional', $validated['correo_institucional'])
            ->where('id_usuario', '!=', $usuario->id_usuario)
            ->exists();

        if ($correoOcupado) {
            return response()->json([
                'mensaje' => 'Este correo institucional ya está vinculado a otra cuenta.',
            ], 422);
        }

        $esPrimerSemestre = ((int)$validated['id_semestre'] === 1);

        if ($esPrimerSemestre) {
            // Verificar si ya usó la oportunidad única de 1er semestre
            if ($usuario->primer_semestre_usado) {
                return response()->json([
                    'mensaje' => 'Ya has utilizado la oportunidad única de plazo especial de 1 semana para estudiantes de primer semestre. Si aún eres estudiante de primer semestre, debes contar con tu correo institucional activo para verificar tu cuenta en el tiempo regular.',
                    'primer_semestre_usado' => true,
                ], 403);
            }

            // 1 semana (7 días) de plazo para activar correo y verificar
            $expiraEn = now()->addDays(7);
            $minutosValidez = 10080;

            // Asignar rol provisional de estudiante de inmediato
            $usuario->primer_semestre_usado = true;
            $usuario->fecha_limite_primer_semestre = $expiraEn;
            $usuario->tipo_usuario = 2; // Acceso activo inmediato
            $usuario->correo_institucional = strtolower($validated['correo_institucional']);
            $usuario->save();

            // Registrar datos provisionales en tb_estudiante
            Estudiante::updateOrCreate(
                ['id_usuario' => $usuario->id_usuario],
                [
                    'correo_institucional' => strtolower($validated['correo_institucional']),
                    'id_carrera' => $validated['id_carrera'],
                    'id_semestre' => $validated['id_semestre'],
                    'fecha_registro' => now(),
                ]
            );
        } else {
            // Semestre 2 o superior: tiempo estándar de 5 minutos
            $expiraEn = now()->addMinutes(5);
            $minutosValidez = 5;
        }

        // Invalidar solicitudes pendientes anteriores para este usuario
        VerificacionRol::where('id_usuario', $usuario->id_usuario)
            ->where('utilizado', 0)
            ->update(['utilizado' => 1]);

        // Generar token único y seguro
        $token = Str::random(60);

        $verificacion = VerificacionRol::create([
            'id_usuario' => $usuario->id_usuario,
            'correo_institucional' => strtolower($validated['correo_institucional']),
            'nuevo_tipo_usuario' => 2, // Estudiante
            'id_carrera' => $validated['id_carrera'],
            'id_semestre' => $validated['id_semestre'],
            'token' => $token,
            'expira_en' => $expiraEn,
            'utilizado' => 0,
            'fecha_creacion' => now(),
        ]);

        // Construir enlace de verificación hacia el frontend en producción
        $urlFrontend = env('FRONTEND_URL', 'https://unimap.zetsuen33.workers.dev');
        $enlaceVerificacion = "{$urlFrontend}/VerificarRol?token={$token}";

        $carreraObj = Carrera::find($validated['id_carrera']);
        $semestreObj = Semestre::find($validated['id_semestre']);

        // Enviar correo electrónico con formato institucional ITFIP
        $datosCorreo = [
            'nombres' => $usuario->nombres,
            'apellidos' => $usuario->apellidos,
            'correo' => $verificacion->correo_institucional,
            'carrera' => $carreraObj ? $carreraObj->carrera : 'Programa Académico',
            'semestre' => $semestreObj ? $semestreObj->semestre : '',
            'enlace' => $enlaceVerificacion,
            'fecha_expiracion' => $expiraEn->format('d/m/Y H:i:s'),
            'es_primer_semestre' => $esPrimerSemestre,
        ];

        try {
            Mail::send([], [], function ($message) use ($verificacion, $datosCorreo) {
                $tiempoAlertaTexto = $datosCorreo['es_primer_semestre']
                    ? "⚠️ <strong>Plazo especial de 1er semestre (Oportunidad Única):</strong> Como estudiante de primer semestre, dispones de <strong>7 días (1 semana)</strong> para activar tu correo institucional y verificar este enlace ({$datosCorreo['fecha_expiracion']}). Durante esta semana cuentas con <strong>acceso provisional a las áreas de Estudiante</strong>. Si no confirmas antes de la fecha límite, tu cuenta volverá automáticamente al rol General de forma irreversible."
                    : "⚠️ <strong>Tiempo límite:</strong> Este enlace caducará automáticamente en <strong>5 minutos</strong> ({$datosCorreo['fecha_expiracion']}). Si no confirmas antes de este lapso, deberás solicitar uno nuevo.";

                $cuerpoHtml = "
                <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e0e0e0; border-radius: 8px; overflow: hidden;'>
                    <div style='background-color: #0b3c5d; padding: 20px; text-align: center; color: #ffffff;'>
                        <h1 style='margin: 0; font-size: 24px; letter-spacing: 1px;'>UniMap - ITFIP</h1>
                        <p style='margin: 5px 0 0; font-size: 14px; opacity: 0.9;'>Instituto Tolimense de Formación Técnica Profesional / Universidad de El Espinal</p>
                    </div>
                    <div style='padding: 30px; background-color: #ffffff;'>
                        <h2 style='color: #0b3c5d; margin-top: 0;'>Confirmación de Cambio a Rol Estudiante</h2>
                        <p style='color: #4a5568; font-size: 15px; line-height: 1.6;'>
                            Hola <strong>{$datosCorreo['nombres']} {$datosCorreo['apellidos']}</strong>,
                        </p>
                        <p style='color: #4a5568; font-size: 15px; line-height: 1.6;'>
                            Has solicitado activar tu cuenta institucional como <strong>Estudiante</strong> en el mapa 3D interactivo UniMap con los siguientes datos académicos:
                        </p>
                        <div style='background-color: #edf2f7; padding: 14px 18px; border-radius: 8px; color: #2d3748; margin-bottom: 20px;'>
                            <p style='margin: 0 0 6px 0;'><strong>Correo Institucional:</strong> {$datosCorreo['correo']}</p>
                            <p style='margin: 0 0 6px 0;'><strong>Carrera:</strong> {$datosCorreo['carrera']}</p>
                            <p style='margin: 0;'><strong>Semestre:</strong> {$datosCorreo['semestre']}</p>
                        </div>
                        <p style='color: #4a5568; font-size: 15px; line-height: 1.6;'>
                            Al confirmar este cambio, obtendrás acceso a <strong>todos los salones, aulas, laboratorios y recorridos</strong> de los bloques del campus.
                        </p>
                        <div style='text-align: center; margin: 30px 0;'>
                            <a href='{$datosCorreo['enlace']}' style='background-color: #3182ce; color: #ffffff; padding: 14px 28px; text-decoration: none; border-radius: 6px; font-weight: bold; font-size: 16px; display: inline-block; box-shadow: 0 4px 6px rgba(50, 50, 93, 0.11);'>
                                🎓 Confirmar Cambio a Estudiante
                            </a>
                        </div>
                        <div style='background-color: #fffaf0; border-left: 4px solid #dd6b20; padding: 12px 16px; border-radius: 4px; margin-bottom: 20px;'>
                            <p style='margin: 0; color: #9c4221; font-size: 13px;'>
                                {$tiempoAlertaTexto}
                            </p>
                        </div>
                        <p style='color: #a0aec0; font-size: 12px; margin-top: 30px;'>
                            Si no solicitaste este cambio, puedes ignorar este mensaje de forma segura.
                        </p>
                    </div>
                    <div style='background-color: #f7fafc; padding: 15px; text-align: center; font-size: 12px; color: #718096; border-top: 1px solid #edf2f7;'>
                        UniMap ITFIP &bull; Campus Universitario El Espinal, Tolima
                    </div>
                </div>
                ";

                $message->to($verificacion->correo_institucional)
                    ->subject('🎓 Confirmación de Cambio de Rol a Estudiante - UniMap ITFIP')
                    ->html($cuerpoHtml);
            });
        } catch (\Throwable $th) {
            Log::error("Error enviando correo de verificación de rol: " . $th->getMessage());
        }

        $mensajeRespuesta = $esPrimerSemestre
            ? '¡Plazo especial activado! Tienes 1 semana (7 días) para activar tu correo institucional (' . $verificacion->correo_institucional . ') y confirmar tu cuenta. Mientras tanto, ya tienes acceso provisional como Estudiante. Si no lo verificas antes del ' . $expiraEn->format('d/m/Y H:i') . ', tu cuenta volverá automáticamente a General y no podrás volver a solicitar este plazo especial.'
            : 'Se ha enviado un enlace de verificación a ' . $verificacion->correo_institucional . '. Revisa tu bandeja de entrada o carpeta de spam para confirmar que el correo está activo y registrado. Tienes 5 minutos para abrir el enlace.';

        return response()->json([
            'mensaje' => $mensajeRespuesta,
            'expira_en' => $expiraEn->toIso8601String(),
            'es_primer_semestre' => $esPrimerSemestre,
            'dias_validez' => $esPrimerSemestre ? 7 : 0,
            'minutos_validez' => $minutosValidez,
            'usuario' => $this->formatearUsuarioConDatos($usuario),
        ], 200);
    }

    // Método para confirmar y aplicar el cambio de rol con token de verificación
    public function verificarCambioRol(Request $request)
    {
        $urlFrontend = env('FRONTEND_URL', 'https://unimap.zetsuen33.workers.dev');
        $token = $request->input('token') ?? $request->query('token');

        if (!$token) {
            if ($request->isMethod('get') && !$request->wantsJson()) {
                return redirect("{$urlFrontend}/VerificarRol?error=token_invalido");
            }
            return response()->json([
                'mensaje' => 'Token de verificación no proporcionado.',
            ], 400);
        }

        $verificacion = VerificacionRol::where('token', $token)->first();

        if (!$verificacion) {
            if ($request->isMethod('get') && !$request->wantsJson()) {
                return redirect("{$urlFrontend}/VerificarRol?error=token_invalido");
            }
            return response()->json([
                'mensaje' => 'El enlace de verificación no es válido.',
            ], 404);
        }

        if ($verificacion->utilizado) {
            if ($request->isMethod('get') && !$request->wantsJson()) {
                return redirect("{$urlFrontend}/VerificarRol?error=token_utilizado");
            }
            return response()->json([
                'mensaje' => 'Este enlace de verificación ya ha sido utilizado anteriormente.',
            ], 400);
        }

        // Validar expiración (7 días si 1er semestre, o 5 min si semestre >= 2)
        if (now()->gt($verificacion->expira_en)) {
            $esPrimerSemestre = ((int)$verificacion->id_semestre === 1);

            if ($esPrimerSemestre) {
                // Revertir rol a General inmediatamente
                $usuario = UsuarioGeneral::where('id_usuario', $verificacion->id_usuario)->first();
                if ($usuario) {
                    $usuario->tipo_usuario = 1;
                    $usuario->fecha_limite_primer_semestre = null;
                    $usuario->save();
                    Estudiante::where('id_usuario', $usuario->id_usuario)->delete();
                }

                if ($request->isMethod('get') && !$request->wantsJson()) {
                    return redirect("{$urlFrontend}/VerificarRol?error=token_expirado&semestre=1");
                }
                return response()->json([
                    'mensaje' => 'El plazo de 1 semana para verificar tu correo institucional de primer semestre ha vencido. Tu cuenta ha vuelto al rol General de forma irreversible.',
                    'expirado' => true,
                    'es_primer_semestre' => true,
                ], 410);
            }

            if ($request->isMethod('get') && !$request->wantsJson()) {
                return redirect("{$urlFrontend}/VerificarRol?error=token_expirado");
            }
            return response()->json([
                'mensaje' => 'El enlace de verificación ha expirado. El tiempo máximo permitido es de 5 minutos. Por favor solicita uno nuevo desde tu perfil.',
                'expirado' => true,
            ], 410);
        }

        $usuario = UsuarioGeneral::where('id_usuario', $verificacion->id_usuario)->first();

        if (!$usuario) {
            return response()->json([
                'mensaje' => 'Usuario no encontrado.',
            ], 404);
        }

        // 1. Confirmar usuario definitivamente como Estudiante (limpiar fecha límite provisional)
        $usuario->tipo_usuario = 2;
        $usuario->correo_institucional = $verificacion->correo_institucional;
        $usuario->fecha_limite_primer_semestre = null; // Verificación definitiva completada
        $usuario->save();

        // 2. Guardar registro en la tabla extendida tb_estudiante
        $estudiante = Estudiante::updateOrCreate(
            ['id_usuario' => $usuario->id_usuario],
            [
                'correo_institucional' => $verificacion->correo_institucional,
                'id_carrera' => $verificacion->id_carrera,
                'id_semestre' => $verificacion->id_semestre,
                'fecha_registro' => now(),
            ]
        );

        // Cargar relaciones para retornar información académica
        $estudiante->load(['carrera', 'semestre']);

        // 3. Marcar token como utilizado
        $verificacion->utilizado = 1;
        $verificacion->save();

        if ($request->isMethod('get') && !$request->wantsJson()) {
            return redirect("{$urlFrontend}/VerificarRol?token={$token}&exito=1");
        }

        return response()->json([
            'mensaje' => '¡Felicitaciones! Tu rol ha sido actualizado a Estudiante exitosamente. Ya tienes acceso a todos los salones.',
            'usuario' => $this->formatearUsuarioConDatos($usuario),
            'estudiante' => $estudiante,
        ], 200);
    }

    // ==============================================================
    // NOTIFICACIONES Y COMUNICADOS PARA USUARIOS
    // ==============================================================
    public function obtenerNotificacionesActivas(): JsonResponse
    {
        $notificaciones = Cache::remember('notificaciones_activas', 300, function () {
            return Notificacion::where('activo', true)
                ->orderBy('id_notificacion', 'desc')
                ->get();
        });

        return response()->json([
            'notificaciones' => $notificaciones,
            'total' => $notificaciones->count(),
        ], 200);
    }

    // ==============================================================
    // ENCUESTAS DE SATISFACCIÓN PARA USUARIOS
    // ==============================================================
    public function obtenerEncuestaActiva(Request $request): JsonResponse
    {
        $idUsuario = $request->query('id_usuario');
        $encuesta = Cache::remember('encuesta_activa', 300, function () {
            return Encuesta::where('activo', true)
                ->orderBy('id_encuesta', 'desc')
                ->first();
        });

        if (!$encuesta) {
            return response()->json([
                'activa' => false,
                'encuesta' => null,
                'ha_respondido' => false,
            ], 200);
        }

        $haRespondido = false;
        if ($idUsuario) {
            $haRespondido = RespuestaEncuesta::where('id_encuesta', $encuesta->id_encuesta)
                ->where('id_usuario', $idUsuario)
                ->exists();
        }

        return response()->json([
            'activa' => true,
            'encuesta' => $encuesta,
            'ha_respondido' => $haRespondido,
        ], 200);
    }

    public function responderEncuesta(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_encuesta' => 'required|integer|exists:tb_encuestas,id_encuesta',
            'id_usuario' => 'required|string',
            'calificacion_general' => 'required|integer|min:1|max:5',
            'facilidad_uso' => 'required|integer|min:1|max:5',
            'calidad_mapa_3d' => 'required|integer|min:1|max:5',
            'comentarios' => 'nullable|string|max:1000',
        ]);

        // Evitar que el mismo usuario responda dos veces la misma encuesta
        $yaRespondio = RespuestaEncuesta::where('id_encuesta', $validated['id_encuesta'])
            ->where('id_usuario', $validated['id_usuario'])
            ->exists();

        if ($yaRespondio) {
            return response()->json([
                'mensaje' => 'Ya has enviado tu respuesta para esta encuesta. ¡Muchas gracias por tu valiosa opinión!',
            ], 400);
        }

        $respuesta = RespuestaEncuesta::create([
            'id_encuesta' => $validated['id_encuesta'],
            'id_usuario' => $validated['id_usuario'],
            'calificacion_general' => $validated['calificacion_general'],
            'facilidad_uso' => $validated['facilidad_uso'],
            'calidad_mapa_3d' => $validated['calidad_mapa_3d'],
            'comentarios' => $validated['comentarios'] ?? null,
        ]);

        return response()->json([
            'mensaje' => '¡Encuesta enviada exitosamente! Tu valoración ayuda a mejorar UniMap 3D.',
            'respuesta' => $respuesta,
        ], 201);
    }

    // Solicitar cambio de rol a Administrativo
    public function solicitarCambioAdministrativo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_usuario' => 'required|string|exists:tb_usuario_general,id_usuario',
            'correo_institucional' => 'nullable|string|email|max:150',
        ], [
            'id_usuario.required' => 'El identificador de usuario es obligatorio.',
            'id_usuario.exists' => 'El usuario no existe.',
        ]);

        $usuario = UsuarioGeneral::where('id_usuario', $validated['id_usuario'])->first();

        if ((int)$usuario->tipo_usuario === 3) {
            return response()->json([
                'mensaje' => 'Ya posees el rol de Administrativo activo.',
                'estado' => 'ya_activo',
            ], 400);
        }

        // Revisar si ya tiene una solicitud pendiente
        $solicitudPendiente = SolicitudAdministrativo::where('id_usuario', $usuario->id_usuario)
            ->where('estado', 'pendiente')
            ->first();

        if ($solicitudPendiente) {
            return response()->json([
                'mensaje' => 'Ya tienes una solicitud pendiente de revisión por el Administrador.',
                'solicitud' => $solicitudPendiente,
                'estado' => 'pendiente',
            ], 200);
        }

        $correo = !empty($validated['correo_institucional'])
            ? strtolower(trim($validated['correo_institucional']))
            : ($usuario->correo_institucional ?? null);

        $solicitud = SolicitudAdministrativo::create([
            'id_usuario' => $usuario->id_usuario,
            'numero_documento' => $usuario->numero_documento,
            'nombres' => $usuario->nombres,
            'apellidos' => $usuario->apellidos,
            'correo_solicitante' => $correo,
            'estado' => 'pendiente',
            'fecha_solicitud' => now(),
        ]);

        return response()->json([
            'mensaje' => 'Solicitud enviada con éxito. El administrador verificará tu documento y autorizará el cambio de rol.',
            'solicitud' => $solicitud,
            'estado' => 'pendiente',
        ], 201);
    }

    // Consultar estado de la solicitud de rol administrativo
    public function obtenerEstadoSolicitudAdministrativo($idUsuario): JsonResponse
    {
        $usuario = UsuarioGeneral::where('id_usuario', $idUsuario)->first();
        if (!$usuario) {
            return response()->json(['mensaje' => 'Usuario no encontrado.'], 404);
        }

        $solicitud = SolicitudAdministrativo::where('id_usuario', $idUsuario)
            ->orderBy('id_solicitud', 'desc')
            ->first();

        $administrativo = Administrativo::where('id_usuario', $idUsuario)->first();

        return response()->json([
            'es_administrativo' => (int)$usuario->tipo_usuario === 3,
            'solicitud' => $solicitud,
            'datos_administrativo' => $administrativo,
        ], 200);
    }
}


