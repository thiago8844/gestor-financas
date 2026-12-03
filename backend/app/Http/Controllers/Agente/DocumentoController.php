<?php

namespace App\Http\Controllers\Agente;

use App\Actions\Agente\GuardarDocumentoAgente;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DocumentoController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'arquivo' => ['required', 'file', 'max:10240', 'extensions:ofx,qfx,csv,xlsx,pdf,png,jpg,jpeg'],
        ]);

        $documento = GuardarDocumentoAgente::executar($request->user()->id, $request->file('arquivo'));
        $request->attributes->set('contagens_agente', ['bytes' => $documento->size]);

        return response()->json(
            ['data' => ['id' => $documento->id, 'nome' => $documento->original_name], 'ja_existia' => !$documento->wasRecentlyCreated],
            $documento->wasRecentlyCreated ? 201 : 200
        );
    }
}
