<?php

namespace App\Actions\Lotes;

use App\Actions\Conciliacao\Exceptions\ConciliacaoException;
use App\Actions\Conciliacao\FecharConciliacao;
use App\Models\Conciliacao;
use App\Models\Conta;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Support\Agente\Dinheiro;
use App\Support\Lotes\Ensaio;

class EfeitoConciliacao
{
    /** Ensaia as propostas selecionadas (e o fechamento) e desfaz: nada fica gravado. */
    public static function executar(LoteAgente $lote): array
    {
        $selecionados = $lote->itens()->where('selecionada', true)->get();
        $contaIds = $selecionados->pluck('to_account_id')->filter()
            ->push(Conciliacao::findOrFail($lote->reconciliation_id)->account_id)->unique();
        $saldos = fn () => Conta::whereKey($contaIds->all())->orderBy('id')->get()
            ->mapWithKeys(fn (Conta $c) => [$c->id => [$c->name, Dinheiro::centavos($c->saldo)]]);
        $antes = self::retrato($lote);
        $saldosAntes = $saldos();

        $ensaio = Ensaio::executar(function () use ($lote, $selecionados, $saldos) {
            $resolucoes = $selecionados->map(function (ItemLoteAgente $item) use ($lote) {
                try {
                    return ['ref' => $item->ref, 'ok' => true, 'texto' => AplicarProposta::executar($lote, $item)['texto']];
                } catch (ConciliacaoException $e) {
                    return ['ref' => $item->ref, 'ok' => false, 'texto' => $e->getMessage()];
                }
            })->values()->all();
            $depois = self::retrato($lote);
            $saldosDepois = $saldos();
            $impedimento = null;

            try {
                FecharConciliacao::finalizar(Conciliacao::findOrFail($lote->reconciliation_id), null);
            } catch (ConciliacaoException $e) {
                $impedimento = $e->getMessage();
            }

            return compact('resolucoes', 'depois', 'saldosDepois', 'impedimento');
        });

        return [
            'conciliacao_id' => $lote->reconciliation_id,
            'resolucoes' => $ensaio['resolucoes'],
            'antes' => $antes,
            'depois' => $ensaio['depois'],
            'contas' => $saldosAntes->map(fn (array $c, int $id) => [
                'conta_id' => $id, 'conta' => $c[0], 'saldo_atual_centavos' => $c[1], 'saldo_depois_centavos' => $ensaio['saldosDepois'][$id][1],
            ])->values()->all(),
            'finalizar' => $lote->finalizar,
            'pode_finalizar' => $ensaio['impedimento'] === null,
            'impedimento_finalizar' => $ensaio['impedimento'],
            'avisos' => !$lote->finalizar && $ensaio['impedimento'] === null
                ? ['Depois destas resoluções o mês pode ser finalizado.'] : [],
        ];
    }

    /** Pendências e prova do saldo, em centavos. */
    private static function retrato(LoteAgente $lote): array
    {
        $conciliacao = Conciliacao::findOrFail($lote->reconciliation_id);
        $saldo = FecharConciliacao::saldos($conciliacao);
        $centavos = fn (?float $v) => $v === null ? null : Dinheiro::centavos($v);

        return [
            ...FecharConciliacao::pendencias($conciliacao),
            'saldo_banco_centavos' => $centavos($saldo['banco']),
            'saldo_app_centavos' => $centavos($saldo['app']),
            'diferenca_centavos' => $centavos($saldo['diferenca']),
        ];
    }
}
