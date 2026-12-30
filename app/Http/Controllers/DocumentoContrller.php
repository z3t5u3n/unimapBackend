<?php

namespace App\Http\Controllers;

//use Illuminate\Http\Request;
use App\Models\Documento;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

// Controlador del Model Documento
class DocumentoContrller extends Controller
{
    //Extraer datos para enviar al formulario (cacheado en disco 1 hora)
    public function index(): JsonResponse
    {
        $documento = Cache::remember('catalogo_documentos', 3600, function () {
            return Documento::all();
        });

        // Envialos al formulario
        return response()->json($documento);
    }
}
