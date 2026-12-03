<?php

namespace App\Actions\Agente;

use App\Models\DocumentoAgente;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class GuardarDocumentoAgente
{
    /** Guarda o documento de origem fora da pasta pública. O mesmo conteúdo é guardado uma vez só. */
    public static function executar(int $userId, UploadedFile $arquivo): DocumentoAgente
    {
        $sha = hash_file('sha256', $arquivo->getRealPath());
        $existente = DocumentoAgente::where('user_id', $userId)->where('sha256', $sha)->first();

        if ($existente) {
            return $existente;
        }

        $tipo = strtolower($arquivo->getClientOriginalExtension());
        $caminho = Storage::disk('local')->putFileAs("agente-documentos/{$userId}", $arquivo, "{$sha}.{$tipo}");

        return DocumentoAgente::createOrFirst(
            ['user_id' => $userId, 'sha256' => $sha],
            [
                'original_name' => mb_substr($arquivo->getClientOriginalName(), 0, 255),
                'type' => $tipo,
                'size' => $arquivo->getSize(),
                'storage_path' => $caminho,
            ]
        );
    }
}
