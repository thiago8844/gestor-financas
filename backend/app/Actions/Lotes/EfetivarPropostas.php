<?php

namespace App\Actions\Lotes;

use App\Actions\Conciliacao\Exceptions\ConciliacaoException;
use App\Actions\Conciliacao\FecharConciliacao;
use App\Models\Conciliacao;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Support\Agente\ErroAgente;
use App\Support\Lotes\RegrasItemLote;
use Illuminate\Support\Collection;

class EfetivarPropostas
{
    /**
     * Grava as propostas selecionadas e, se pedido, fecha o mês. Tudo ou nada: chamar dentro da
     * transação que bloqueia o lote.
     *
     * @return array{lancamentos: int, conciliacao_id: int, finalizada: bool}
     */
    public static function executar(LoteAgente $lote, Collection $selecionados): array
    {
        $criados = 0;

        /** @var ItemLoteAgente $item */
        foreach ($selecionados as $item) {
            RegrasItemLote::colunas($lote, $item->ref, $item->paraEntrada());

            try {
                $feito = AplicarProposta::executar($lote, $item);
            } catch (ConciliacaoException $e) {
                throw new ErroAgente('PROPOSTA_RECUSADA', "Item {$item->ref}: {$e->getMessage()} Nada foi gravado.", 409, ['ref' => $item->ref]);
            }

            Transacao::whereKey($feito['criados'])->update(['agent_batch_item_id' => $item->id]);
            $criados += count($feito['criados']);
            $item->update(['resultado' => ['texto' => $feito['texto'], 'criados' => $feito['criados']]]);
        }

        if ($lote->finalizar) {
            try {
                // A observação de uma diferença de saldo só o usuário escreve, na tela da conciliação.
                FecharConciliacao::finalizar(Conciliacao::findOrFail($lote->reconciliation_id), null);
            } catch (ConciliacaoException $e) {
                throw new ErroAgente('NAO_PODE_FINALIZAR', "{$e->getMessage()} Nada foi gravado.", 409);
            }
        }

        return ['lancamentos' => $criados, 'conciliacao_id' => $lote->reconciliation_id, 'finalizada' => $lote->finalizar];
    }
}
