<?php

namespace App\Actions\Agente;

use App\Models\Conciliacao;
use App\Models\LoteAgente;
use App\Support\Agente\ErroAgente;

class AbrirLoteConciliacao
{
    /** O rascunho aberto daquela conciliação, ou um novo. */
    public static function executar(Conciliacao $conciliacao, ?int $documentoId = null): LoteAgente
    {
        if ($conciliacao->isFinalizada()) {
            throw new ErroAgente('CONCILIACAO_FINALIZADA', 'A conciliação já foi finalizada. Só o usuário reabre, na tela.', 409, [
                'conciliacao_id' => $conciliacao->id,
            ]);
        }

        $lotes = LoteAgente::where('user_id', $conciliacao->user_id)->where('reconciliation_id', $conciliacao->id);

        if ($aberto = (clone $lotes)->where('status', LoteAgente::RASCUNHO)->latest('id')->first()) {
            return $aberto;
        }

        $conta = $conciliacao->conta?->name;

        return LoteAgente::createOrFirst(
            ['user_id' => $conciliacao->user_id, 'ref_cliente' => "conciliacao-{$conciliacao->id}-" . ($lotes->count() + 1)],
            [
                'tipo' => LoteAgente::CONCILIACAO,
                'titulo' => "Conciliação {$conta} {$conciliacao->reference_month->format('m/Y')}",
                'reconciliation_id' => $conciliacao->id,
                'mes_referencia' => $conciliacao->reference_month,
                'document_id' => $documentoId,
            ],
        );
    }
}
