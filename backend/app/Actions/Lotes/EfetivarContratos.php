<?php

namespace App\Actions\Lotes;

use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Support\Agente\ErroAgente;
use DomainException;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class EfetivarContratos
{
    /**
     * Aplica os itens na ordem em que foram criados. Chamar com o lote bloqueado.
     *
     * @param Collection<int, ItemLoteAgente> $selecionados
     */
    public static function executar(LoteAgente $lote, Collection $selecionados): array
    {
        $operacoes = [];
        $criados = 0;
        $apagados = 0;

        foreach ($selecionados as $item) {
            try {
                $feito = ExecutarContrato::executar($lote, $item);
            } catch (DomainException|InvalidArgumentException $erro) {
                throw new ErroAgente('OPERACAO_RECUSADA', "Nada foi gravado. Item {$item->ref}: {$erro->getMessage()}", 409, ['ref' => $item->ref]);
            }

            $item->update(['resultado' => ['contrato' => array_diff_key($feito, array_flip(['texto', 'apagados']))]]);
            $criados += count($feito['criados']);
            $apagados += $feito['apagados'];
            $operacoes[] = ['ref' => $item->ref, "{$feito['tipo']}_id" => $feito['id'], 'texto' => $feito['texto']];
        }

        return ['lancamentos' => $criados, 'apagados' => $apagados, 'operacoes' => $operacoes];
    }
}
