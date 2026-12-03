<?php

namespace App\Actions\Agente;

use App\Actions\Ofx\ConfirmarImportacaoOfx;
use App\Actions\Ofx\Exceptions\OfxImportacaoJaFinalizadaException;
use App\Actions\Ofx\Exceptions\OfxVersaoDesatualizadaException;
use App\Enums\OfxImportItemStatus;
use App\Enums\OfxImportStatus;
use App\Models\OfxImport;
use App\Support\Agente\CodigoConfirmacao;
use App\Support\Agente\ErroAgente;
use Illuminate\Support\Facades\DB;

class EfetivarOfxAgente
{
    public static function executar(OfxImport $import, ?int $tokenId, int $versao, string $codigo): array
    {
        $hash = hash('sha256', $codigo);

        // Repetir o mesmo pedido (resposta perdida, por exemplo) devolve o mesmo resultado.
        if (self::jaEfetivadaCom($import, $hash)) {
            return self::resultado($import);
        }

        if ($import->status !== OfxImportStatus::STAGED) {
            throw new ErroAgente('LOTE_FINALIZADO', 'Esta importação já foi confirmada ou desfeita.', 409);
        }

        if ($import->versao !== $versao) {
            throw new ErroAgente('VERSAO_ANTIGA', 'O rascunho mudou. Gere uma nova prévia.', 409, ['versao' => $import->versao]);
        }

        $pendentes = $import->itens()->where('status', OfxImportItemStatus::PENDENTE)->get();

        if ($pendentes->where('revisar', true)->isNotEmpty()) {
            throw new ErroAgente('HA_ITENS_PARA_REVISAR', 'Há linhas para revisar; nada foi gravado.', 409, [
                'itens' => $pendentes->where('revisar', true)->pluck('id')->values()->all(),
            ]);
        }

        $ids = $pendentes->where('selecionada', true)->pluck('id')->all();

        if (!CodigoConfirmacao::confere($codigo, $import->user_id, $tokenId, "ofx:{$import->id}", $versao, $ids)) {
            throw new ErroAgente('CODIGO_INVALIDO', 'Código de confirmação inválido ou vencido. Gere uma nova prévia.', 409);
        }

        try {
            DB::transaction(function () use ($import, $ids, $versao, $hash) {
                ConfirmarImportacaoOfx::executar($import, $ids, $versao);
                OfxImport::whereKey($import->id)->update(['codigo_efetivacao_hash' => $hash]);
            });
        } catch (OfxImportacaoJaFinalizadaException) {
            if (!self::jaEfetivadaCom($import->fresh(), $hash)) {
                throw new ErroAgente('LOTE_FINALIZADO', 'Esta importação já foi confirmada ou desfeita.', 409);
            }
        } catch (OfxVersaoDesatualizadaException $e) {
            throw new ErroAgente('VERSAO_ANTIGA', $e->getMessage(), 409);
        }

        return self::resultado($import->fresh());
    }

    private static function jaEfetivadaCom(OfxImport $import, string $hash): bool
    {
        return $import->status === OfxImportStatus::CONFIRMED && $import->codigo_efetivacao_hash === $hash;
    }

    private static function resultado(OfxImport $import): array
    {
        return [
            'alvo' => "ofx:{$import->id}",
            'status' => $import->status->value,
            'importadas' => $import->imported_transactions,
            'ignoradas' => $import->ignored_transactions,
            'duplicadas' => $import->duplicate_transactions,
            'efetivada_em' => $import->finalizada_at,
        ];
    }
}
