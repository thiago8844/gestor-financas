<?php

namespace App\Support\Lotes;

use App\Actions\Faturas\ResolverFaturaCompra;
use App\Models\ItemLoteAgente;
use Carbon\Carbon;

/** O que um item vai virar quando efetivado. Só calcula: não grava nem cria fatura. */
class PlanoDoItem
{
    /**
     * Movimentos em conta (DESPESA, RECEITA, TRANSFERENCIA).
     *
     * @return array<int, array{conta_id: int, tipo: string, valor_centavos: int, pago: bool, data: Carbon}>
     */
    public static function movimentos(ItemLoteAgente $item): array
    {
        if ($item->acao === ItemLoteAgente::DESPESA_CARTAO) {
            return [];
        }

        if ($item->acao === ItemLoteAgente::TRANSFERENCIA) {
            return array_map(fn (array $lado) => [
                'conta_id' => (int) $lado[0], 'tipo' => $lado[1], 'valor_centavos' => $item->valor_centavos,
                'pago' => true, 'data' => $item->data->copy(),
            ], [[$item->account_id, 'EXPENSE'], [$item->to_account_id, 'INCOME']]);
        }

        $dados = $item->dados ?? [];
        $vencimento = isset($dados['vencimento']) ? Carbon::parse($dados['vencimento']) : $item->data->copy();
        $parcelado = $item->parcelas() > 1;
        $movimentos = [];

        foreach ($item->valoresParcelasCentavos() as $i => $valor) {
            $pago = $parcelado ? $i < ($dados['parcelas_pagas'] ?? 0) : (bool) $dados['pago'];

            $movimentos[] = [
                'conta_id' => (int) $item->account_id,
                'tipo' => $item->tipoLancamento()->value,
                'valor_centavos' => $valor,
                'pago' => $pago,
                // À vista e pago: o dia do pagamento. Senão: o vencimento da parcela.
                'data' => !$parcelado && $pago ? $item->data->copy() : $vencimento->copy()->addMonthsNoOverflow($i),
            ];
        }

        return $movimentos;
    }

    /**
     * Em que fatura cai cada parcela de uma compra no cartão.
     *
     * @return array<int, array{mes: Carbon, valor_centavos: int}> crédito vem negativo
     */
    public static function faturas(ItemLoteAgente $item): array
    {
        if ($item->acao !== ItemLoteAgente::DESPESA_CARTAO || !$item->cartao) {
            return [];
        }

        $primeira = ResolverFaturaCompra::referenciaFaturaParaCompra($item->cartao, $item->data->copy());
        $sinal = $item->tipoLancamento()->value === 'INCOME' ? -1 : 1;

        return collect($item->valoresParcelasCentavos())
            ->map(fn (int $valor, int $i) => ['mes' => $primeira->copy()->addMonthsNoOverflow($i), 'valor_centavos' => $sinal * $valor])
            ->all();
    }
}
