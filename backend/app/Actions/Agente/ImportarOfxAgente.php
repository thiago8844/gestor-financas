<?php

namespace App\Actions\Agente;

use App\Actions\Ofx\AnalisarImportacaoOfx;
use App\Actions\Ofx\Exceptions\OfxArquivoDuplicadoException;
use App\Actions\Ofx\Exceptions\OfxContaNaoInformadaException;
use App\Actions\Ofx\ImportarArquivoOfx;
use App\Enums\OfxImportStatus;
use App\Models\Conta;
use App\Models\DocumentoAgente;
use App\Models\OfxImport;
use App\Support\Agente\ErroAgente;
use App\Support\Ofx\Exceptions\OfxParseException;
use Illuminate\Http\UploadedFile;

class ImportarOfxAgente
{
    /** @return array{0: OfxImport, 1: bool} a importação e se ela já existia */
    public static function executar(int $userId, UploadedFile $arquivo, ?int $contaId, bool $lembrarConta): array
    {
        try {
            $importacao = ImportarArquivoOfx::executar($userId, $arquivo, $contaId, $lembrarConta);
            $jaExistia = false;
        } catch (OfxArquivoDuplicadoException $e) {
            // Reenviar o mesmo arquivo devolve o mesmo rascunho.
            $importacao = $e->importacaoExistente;
            $jaExistia = true;
        } catch (OfxContaNaoInformadaException $e) {
            throw new ErroAgente('CONTA_NAO_IDENTIFICADA', $e->getMessage() . ' Envie novamente informando conta_id.', 422, [
                'contas' => Conta::where('user_id', $userId)->orderBy('name')->get()
                    ->map(fn (Conta $c) => ['id' => $c->id, 'nome' => $c->name])->all(),
            ]);
        } catch (OfxParseException $e) {
            throw new ErroAgente('ARQUIVO_INVALIDO', $e->getMessage());
        }

        if ($importacao->status === OfxImportStatus::STAGED && $importacao->analisada_at === null) {
            AnalisarImportacaoOfx::executar($importacao);
        }

        $importacao = $importacao->fresh(['conta']);

        if ($importacao->storage_path) {
            DocumentoAgente::firstOrCreate(
                ['user_id' => $userId, 'sha256' => $importacao->file_hash],
                [
                    'original_name' => $importacao->original_filename,
                    'type' => 'ofx',
                    'size' => $arquivo->getSize(),
                    'storage_path' => $importacao->storage_path,
                ]
            );
        }

        return [$importacao, $jaExistia];
    }
}
