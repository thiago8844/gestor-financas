<?php

namespace App\Actions\Lotes;

use App\Models\Conta;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Support\Agente\CodigoConfirmacao;
use App\Support\Agente\Dinheiro;
use App\Support\Lotes\PlanoDoItem;
use Illuminate\Support\Collection;

class MontarPreviaLote
{
    /** O que vai acontecer se efetivar agora, com o código que amarra a efetivação a esta versão. */
    public static function executar(LoteAgente $lote, ?int $tokenId): array
    {
        $lote = $lote->comBloqueio(function (LoteAgente $lote) {
            $lote->exigirRascunho();
            AnalisarLote::reabrirDuvidasNovas($lote);

            return $lote->fresh();
        });

        $itens = $lote->itens()->with('cartao')->get();
        $selecionados = $itens->where('selecionada', true);
        $revisar = $itens->where('revisar', true);
        $bloqueios = [];

        if ($revisar->isNotEmpty()) {
            $bloqueios[] = "Há {$revisar->count()} item(ns) para revisar. Decida importar ou ignorar cada um.";
        }

        // Fatura em que tudo já está no app ainda vale efetivar: registra a conferência.
        if ($selecionados->isEmpty() && !self::valeSemSelecao($lote, $itens)) {
            $bloqueios[] = 'Nenhum item selecionado para lançar.';
        }

        $efeito = match (true) {
            $lote->ehFatura() => EfeitoFatura::executar($lote),
            $lote->ehConciliacao() => EfeitoConciliacao::executar($lote),
            $lote->ehContratos() => EfeitoContratos::executar($lote),
            default => self::efeito($selecionados),
        };
        $avisos = $efeito['avisos'] ?? [];

        if ($lote->ehFatura() && !EfeitoFatura::fecha($efeito) && blank($lote->justificativa)) {
            $bloqueios[] = 'O total não fecha com o informado. Corrija as linhas ou registre a justificativa do usuário.';
        }

        if ($lote->ehConciliacao()) {
            foreach ($efeito['resolucoes'] as $resolucao) {
                if (!$resolucao['ok']) {
                    $bloqueios[] = "Item {$resolucao['ref']}: {$resolucao['texto']}";
                }
            }

            if ($lote->finalizar && !$efeito['pode_finalizar']) {
                $bloqueios[] = "Não dá para finalizar: {$efeito['impedimento_finalizar']}";
            }
        }

        if ($lote->ehContratos()) {
            foreach ($efeito['operacoes'] as $operacao) {
                if (!$operacao['ok']) {
                    $bloqueios[] = "Item {$operacao['ref']}: {$operacao['texto']}";
                }
            }
        }

        if ($fora = $itens->count() - $selecionados->count()) {
            $avisos[] = "{$fora} item(ns) não selecionado(s) não serão lançados.";
        }

        return [
            'alvo' => "lote:{$lote->id}",
            'versao' => $lote->versao,
            ...$efeito,
            'contagens' => [
                'lancar' => $selecionados->count(),
                'ignorar' => $fora,
                'revisar' => $revisar->count(),
            ],
            'bloqueios' => $bloqueios,
            'avisos' => $avisos,
            'codigo_confirmacao' => $bloqueios ? null : CodigoConfirmacao::emitir(
                $lote->user_id, $tokenId, "lote:{$lote->id}", $lote->versao, $selecionados->pluck('id')->all()
            ),
        ];
    }

    /** Fatura já toda lançada registra a conferência; conciliação pode ser só o fechamento. */
    public static function valeSemSelecao(LoteAgente $lote, Collection $itens): bool
    {
        return ($lote->ehFatura() && $itens->isNotEmpty()) || ($lote->ehConciliacao() && $lote->finalizar);
    }

    /**
     * Efeito dos itens: no saldo das contas (só o que já está pago mexe no saldo) e nas faturas.
     *
     * @param Collection<int, ItemLoteAgente> $itens
     * @return array{contas: array, cartoes: array}
     */
    public static function efeito(Collection $itens): array
    {
        $contas = $itens->flatMap(fn (ItemLoteAgente $i) => PlanoDoItem::movimentos($i))
            ->groupBy('conta_id')
            ->map(function (Collection $movimentos, int $contaId) {
                $conta = Conta::find($contaId);

                if (!$conta) {
                    return null;
                }

                $soma = fn (string $tipo, bool $pago) => (int) $movimentos->where('tipo', $tipo)->where('pago', $pago)->sum('valor_centavos');
                $saldo = Dinheiro::centavos($conta->saldo);

                return [
                    'conta_id' => $conta->id,
                    'conta' => $conta->name,
                    'entradas_centavos' => $soma('INCOME', true),
                    'saidas_centavos' => $soma('EXPENSE', true),
                    'a_receber_centavos' => $soma('INCOME', false),
                    'a_pagar_centavos' => $soma('EXPENSE', false),
                    'saldo_atual_centavos' => $saldo,
                    'saldo_depois_centavos' => $saldo + $soma('INCOME', true) - $soma('EXPENSE', true),
                ];
            })
            ->filter()
            ->values()
            ->all();

        $cartoes = $itens->flatMap(fn (ItemLoteAgente $i) => array_map(
            fn (array $p) => ['cartao_id' => $i->card_id, 'cartao' => $i->cartao->name, 'fatura' => $p['mes']->format('Y-m'), 'valor_centavos' => $p['valor_centavos']],
            PlanoDoItem::faturas($i)
        ))
            ->groupBy(fn (array $p) => $p['cartao_id'] . '|' . $p['fatura'])
            ->map(fn (Collection $g) => [...$g->first(), 'valor_centavos' => (int) $g->sum('valor_centavos')])
            ->sortBy(['cartao', 'fatura'])
            ->values()
            ->all();

        return ['contas' => $contas, 'cartoes' => $cartoes];
    }
}
