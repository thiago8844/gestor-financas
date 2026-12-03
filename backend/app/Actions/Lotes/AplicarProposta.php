<?php

namespace App\Actions\Lotes;

use App\Actions\Conciliacao\Exceptions\ConciliacaoException;
use App\Actions\Conciliacao\ResolverItemConciliacao;
use App\Actions\Conciliacao\ResolverPagamentoFaturaConciliacao;
use App\Actions\Conciliacao\SoNoAppConciliacao;
use App\Models\Conciliacao;
use App\Models\ConciliacaoItem;
use App\Models\Fatura;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;

class AplicarProposta
{
    /**
     * Grava uma proposta pelas mesmas ações da tela de conciliação.
     *
     * @return array{texto: string, criados: int[], acao: ?string}
     * @throws ConciliacaoException
     */
    public static function executar(LoteAgente $lote, ItemLoteAgente $item): array
    {
        $dados = $item->dados ?? [];
        // Relido a cada proposta: a anterior pode ter mudado linhas e vínculos.
        $conciliacao = Conciliacao::findOrFail($lote->reconciliation_id);
        $linha = fn (): ConciliacaoItem => $conciliacao->itens()->find($dados['linha_id'])
            ?? throw new ConciliacaoException('A linha do extrato não existe mais.');
        $feito = fn (string $texto, array $criados = [], ?string $acao = null) => compact('texto', 'criados', 'acao');

        switch ($item->acao) {
            case ItemLoteAgente::VINCULAR:
                ResolverItemConciliacao::vincular($linha(), $dados['chave'], $dados['ajustar_valor'] ?? false, $dados['ajustar_data'] ?? false);

                return $feito('Linha conciliada com o lançamento do app.');

            case ItemLoteAgente::LANCAR:
                $transacao = ResolverItemConciliacao::lancar($linha(), [
                    'description' => $item->descricao, 'category_id' => $item->category_id, 'budget_id' => $item->budget_id,
                ]);

                return $feito('Lançado e conciliado.', [$transacao->id]);

            case ItemLoteAgente::TRANSFERIR:
                $transferencia = ResolverItemConciliacao::transferir($linha(), (int) $item->to_account_id, $item->descricao);

                return $feito('Transferência lançada e conciliada.', $transferencia->transacoes()->pluck('id')->all());

            case ItemLoteAgente::PAGAR_FATURA:
                return self::pagarFatura($lote, $item, $linha());

            case ItemLoteAgente::ADIAR:
                ResolverItemConciliacao::adiar($linha(), $dados['nota'] ?? null);

                return $feito('Linha adiada: segura o fechamento do mês.');

            case ItemLoteAgente::IGNORAR_LINHA:
                ResolverItemConciliacao::ignorar($linha(), $dados['nota']);

                return $feito('Linha ignorada, com o motivo registrado.');

            case ItemLoteAgente::MANTER_SO_APP:
                if (SoNoAppConciliacao::manter($conciliacao, [$dados['chave']], $dados['nota']) === 0) {
                    throw new ConciliacaoException('Lançamento não encontrado ou já conciliado.');
                }

                return $feito('Mantido só no app, com o motivo registrado.');

            default:
                SoNoAppConciliacao::voltarParaPendente($conciliacao, $dados['chave']);

                return $feito('Lançamento voltou para pendente.');
        }
    }

    private static function pagarFatura(LoteAgente $lote, ItemLoteAgente $item, ConciliacaoItem $linha): array
    {
        $fatura = Fatura::where('user_id', $lote->user_id)->find($item->dados['fatura_id'])
            ?? throw new ConciliacaoException('Fatura não encontrada.');
        $ultimo = (int) Transacao::where('invoice_id', $fatura->id)->max('id');
        // Descrição igual à da linha do extrato significa que ninguém escolheu uma para o ajuste.
        $descricao = $item->descricao === mb_substr((string) $linha->description, 0, 255) ? null : $item->descricao;

        $r = ResolverPagamentoFaturaConciliacao::executar($linha, $fatura, [
            'ajuste_descricao' => $descricao, 'category_id' => $item->category_id,
        ]);
        $moeda = fn (float $v) => 'R$ ' . number_format(abs($v), 2, ',', '.');

        return [
            'texto' => match ($r['acao']) {
                'PAGA' => 'Fatura paga e conciliada.',
                'PAGA_PARCIAL' => "Pagamento parcial: {$moeda($r['levado'])} vão para a próxima fatura.",
                'AJUSTADA_E_PAGA' => "Lança ajuste de {$moeda($r['ajuste'])} na fatura, paga e concilia.",
                'AJUSTADA' => "Lança ajuste de {$moeda($r['ajuste'])} " . ($r['ajuste'] > 0 ? '(despesa)' : '(crédito)') . ' na fatura e concilia.',
                default => 'Pagamento da fatura conciliado.',
            },
            'criados' => Transacao::where('invoice_id', $fatura->id)->where('id', '>', $ultimo)->whereNull('transfer_id')->pluck('id')->all(),
            'acao' => $r['acao'],
        ];
    }
}
