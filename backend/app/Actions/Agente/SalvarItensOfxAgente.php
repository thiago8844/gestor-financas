<?php

namespace App\Actions\Agente;

use App\Enums\OfxImportItemStatus;
use App\Enums\OfxImportStatus;
use App\Models\OfxImport;
use App\Support\Agente\ErroAgente;
use App\Support\Duplicatas\MotivoRevisao;
use Illuminate\Support\Facades\DB;

class SalvarItensOfxAgente
{
    public const IMPORTAR = 'IMPORTAR';
    public const IGNORAR = 'IGNORAR';

    /**
     * Grava edições do agente no rascunho. Repetir o mesmo pedido não muda nada e é aceito mesmo
     * com versão antiga.
     *
     * @param array<int, array<string, mixed>> $edicoes
     * @return int quantas linhas mudaram
     */
    public static function executar(OfxImport $import, int $versao, array $edicoes): int
    {
        return DB::transaction(function () use ($import, $versao, $edicoes) {
            $import = OfxImport::whereKey($import->id)->lockForUpdate()->firstOrFail();

            if ($import->status !== OfxImportStatus::STAGED) {
                throw new ErroAgente('LOTE_FINALIZADO', 'Esta importação já foi confirmada ou desfeita.', 409);
            }

            $itens = $import->itens()->whereIn('id', array_column($edicoes, 'id'))->get()->keyBy('id');
            $mudados = [];
            $editadosPeloUsuario = [];

            foreach ($edicoes as $edicao) {
                $item = $itens->get($edicao['id']);

                if (!$item || $item->status !== OfxImportItemStatus::PENDENTE) {
                    throw new ErroAgente('ITEM_INVALIDO', "A linha {$edicao['id']} não está pendente nesta importação.");
                }

                foreach (['descricao', 'category_id', 'budget_id'] as $campo) {
                    if (array_key_exists($campo, $edicao)) {
                        $item->{$campo} = $edicao[$campo];
                    }
                }

                if (isset($edicao['decisao'])) {
                    $importar = $edicao['decisao'] === self::IMPORTAR;

                    if ($importar && $item->motivo_revisao === MotivoRevisao::PAGAMENTO_DE_FATURA) {
                        throw new ErroAgente(
                            'PAGAMENTO_DE_FATURA',
                            "A linha {$item->id} parece pagamento de fatura e não vira despesa. Resolva pela conciliação, ou o usuário decide na tela."
                        );
                    }

                    $item->selecionada = $importar;
                    $item->revisar = false;
                }

                $item->dispensarFaltaDeCategoria();

                if (!$item->isDirty()) {
                    continue;
                }

                if ($item->editado_pelo_usuario_at && empty($edicao['sobrescrever_edicao_usuario'])) {
                    $editadosPeloUsuario[] = $item->id;
                    continue;
                }

                $mudados[] = $item;
            }

            if ($editadosPeloUsuario) {
                throw new ErroAgente(
                    'EDITADO_PELO_USUARIO',
                    'Há linhas que o usuário editou na tela. Só sobrescreva se ele pedir, com sobrescrever_edicao_usuario.',
                    409,
                    ['itens' => $editadosPeloUsuario]
                );
            }

            if (!$mudados) {
                return 0;
            }

            if ($import->versao !== $versao) {
                throw new ErroAgente('VERSAO_ANTIGA', 'O rascunho mudou. Leia novamente antes de salvar.', 409, ['versao' => $import->versao]);
            }

            foreach ($mudados as $item) {
                $item->save();
            }

            $import->increment('versao');

            return count($mudados);
        });
    }
}
