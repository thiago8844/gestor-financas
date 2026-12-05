<?php

namespace App\Actions\Lotes;

use App\Actions\Cartoes\CriarDespesaCartao;
use App\Actions\CriarTransacaoParcelada;
use App\Actions\Faturas\LancarNaFatura;
use App\Actions\Faturas\LancarParcelasRestantes;
use App\Actions\Faturas\RegistrarAuditoriaFatura;
use App\Actions\Faturas\ResolverFaturaCompra;
use App\Actions\Transferencias\SalvarTransferencia;
use App\Enums\TransactionStatus;
use App\Models\Fatura;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Support\Agente\CodigoConfirmacao;
use App\Support\Agente\ErroAgente;
use App\Support\Lotes\ImpressaoLancamento;
use App\Support\Lotes\PlanoDoItem;
use App\Support\Lotes\RegrasItemLote;
use Illuminate\Support\Collection;

class EfetivarLote
{
    /**
     * Grava os itens selecionados, tudo ou nada.
     *
     * @param array{codigo: string, token_id: ?int}|null $confirmacao exigida do agente; a tela efetiva
     *        com o usuário olhando e manda só a versão
     */
    public static function executar(LoteAgente $lote, int $versao, ?array $confirmacao = null): array
    {
        $hash = $confirmacao ? hash('sha256', $confirmacao['codigo']) : null;
        $repetida = fn (LoteAgente $l) => $l->status === LoteAgente::EFETIVADO
            && ($hash === null || $l->codigo_efetivacao_hash === $hash);

        // A reabertura de dúvidas precisa ficar gravada mesmo quando a efetivação é recusada.
        $reabriu = $lote->comBloqueio(function (LoteAgente $lote) use ($versao, $repetida) {
            if ($repetida($lote)) {
                return false;
            }

            $lote->exigirRascunho();
            $lote->exigirVersao($versao);

            return AnalisarLote::reabrirDuvidasNovas($lote);
        });

        if ($reabriu) {
            throw new ErroAgente(
                'HA_ITENS_PARA_REVISAR',
                'Apareceu possível duplicata desde a análise; nada foi gravado. Leia o lote e decida os itens para revisar.',
                409,
                ['versao' => $lote->fresh()->versao]
            );
        }

        return $lote->comBloqueio(function (LoteAgente $lote) use ($versao, $confirmacao, $hash, $repetida) {
            // Repetir o mesmo pedido (resposta perdida, por exemplo) devolve o mesmo resultado.
            if ($repetida($lote)) {
                return $lote->resultado;
            }

            $lote->exigirRascunho();
            $lote->exigirVersao($versao);

            $itens = $lote->itens()->get();

            if ($itens->where('revisar', true)->isNotEmpty()) {
                throw new ErroAgente('HA_ITENS_PARA_REVISAR', 'Há itens para revisar; nada foi gravado.', 409, [
                    'refs' => $itens->where('revisar', true)->pluck('ref')->values()->all(),
                ]);
            }

            $selecionados = $itens->where('selecionada', true);

            if ($selecionados->isEmpty() && !MontarPreviaLote::valeSemSelecao($lote, $itens)) {
                throw new ErroAgente('NADA_SELECIONADO', 'Nenhum item selecionado para lançar.', 409);
            }

            if ($confirmacao && !CodigoConfirmacao::confere(
                $confirmacao['codigo'], $lote->user_id, $confirmacao['token_id'], "lote:{$lote->id}", $versao, $selecionados->pluck('id')->all()
            )) {
                throw new ErroAgente('CODIGO_INVALIDO', 'Código de confirmação inválido ou vencido. Gere uma nova prévia.', 409);
            }

            if ($lote->ehContratos()) {
                return self::concluir($lote, $itens, $selecionados, $hash, EfetivarContratos::executar($lote, $selecionados));
            }

            if ($lote->ehConciliacao()) {
                return self::concluir($lote, $itens, $selecionados, $hash, EfetivarPropostas::executar($lote, $selecionados));
            }

            $fatura = null;

            if ($lote->ehFatura()) {
                if (!EfeitoFatura::fecha(EfeitoFatura::executar($lote)) && blank($lote->justificativa)) {
                    throw new ErroAgente('TOTAL_NAO_FECHA', 'O total não fecha com o informado e não há justificativa; nada foi gravado.', 409);
                }

                $fatura = ResolverFaturaCompra::localizarOuCriarPorReferencia($lote->cartao, $lote->mes_referencia);
                $fatura = Fatura::whereKey($fatura->id)->lockForUpdate()->firstOrFail();
            }

            $criados = 0;
            $preenchidos = 0;

            foreach ($selecionados as $item) {
                // Conta, cartão ou categoria podem ter sido excluídos desde o rascunho.
                RegrasItemLote::colunas($lote, $item->ref, $item->paraEntrada());

                $preencher = $item->acao === ItemLoteAgente::PREENCHER_VALOR;
                // A fatura é relida a cada linha: o lançamento anterior muda o resumo dela.
                $ids = $fatura ? self::lancarNaFatura($fatura->fresh(), $item) : self::lancar($lote->user_id, $item);

                if ($preencher) {
                    $preenchidos++;
                } else {
                    Transacao::whereKey($ids)->update(['agent_batch_item_id' => $item->id]);
                    $criados += count($ids);
                }

                $item->update(['resultado' => [
                    'preenchido' => $preencher,
                    'lancamentos' => Transacao::whereKey($ids)->orderBy('id')->get()
                        ->mapWithKeys(fn (Transacao $t) => [$t->id => ImpressaoLancamento::de($t)])->all(),
                ]]);
            }

            $auditoria = $fatura
                ? RegistrarAuditoriaFatura::executar($fatura, $lote->total_informado_centavos / 100, $lote->justificativa)
                : null;

            return self::concluir($lote, $itens, $selecionados, $hash, [
                'lancamentos' => $criados,
                ...($auditoria ? [
                    'preenchidos' => $preenchidos,
                    'auditoria' => [
                        'total_banco_centavos' => $lote->total_informado_centavos,
                        'diferenca_centavos' => (int) round((float) $auditoria->difference * 100),
                    ],
                ] : []),
            ]);
        });
    }

    private static function concluir(LoteAgente $lote, Collection $itens, Collection $selecionados, ?string $hash, array $feito): array
    {
        $resultado = [
            'alvo' => "lote:{$lote->id}",
            'status' => LoteAgente::EFETIVADO,
            'itens' => $selecionados->count(),
            'ignorados' => $itens->count() - $selecionados->count(),
            'efetivado_em' => now()->toIso8601String(),
            ...$feito,
        ];

        $lote->update([
            'status' => LoteAgente::EFETIVADO,
            'versao' => $lote->versao + 1,
            'resultado' => $resultado,
            'codigo_efetivacao_hash' => $hash,
            'efetivado_at' => now(),
        ]);

        return $resultado;
    }

    /** @return int[] IDs dos lançamentos criados (ou preenchidos) na fatura do lote */
    private static function lancarNaFatura(Fatura $fatura, ItemLoteAgente $item): array
    {
        if ($item->acao === ItemLoteAgente::PREENCHER_VALOR) {
            $alvo = Transacao::findOrFail($item->dados['lancamento_id']);
            $alvo->update(['amount' => $item->valor_centavos / 100]);

            return [$alvo->id];
        }

        $dados = [
            'type' => $item->tipoLancamento()->value,
            'amount' => $item->valor_centavos / 100,
            'description' => $item->descricao,
            'accrual_date' => $item->data->toDateString(),
            'category_id' => $item->category_id,
            'budget_id' => $item->budget_id,
        ];

        if ($item->acao === ItemLoteAgente::PARCELA) {
            return LancarParcelasRestantes::executar($fatura, [
                ...$dados,
                'parcela_atual' => $item->dados['parcela_atual'],
                'parcelas_total' => $item->dados['parcelas_total'],
            ])->pluck('id')->all();
        }

        return [LancarNaFatura::executar($fatura, $dados)->id];
    }

    /** @return int[] IDs dos lançamentos criados, pelas mesmas ações usadas pelas telas */
    private static function lancar(int $userId, ItemLoteAgente $item): array
    {
        $dados = $item->dados ?? [];
        $valores = $item->valoresParcelasCentavos();

        if ($item->acao === ItemLoteAgente::TRANSFERENCIA) {
            return SalvarTransferencia::executar($userId, [
                'from_account_id' => $item->account_id,
                'to_account_id' => $item->to_account_id,
                'amount' => $item->valor_centavos / 100,
                'date' => $item->data->toDateString(),
                'description' => $item->descricao,
            ])->transacoes()->pluck('id')->all();
        }

        if ($item->acao === ItemLoteAgente::DESPESA_CARTAO) {
            return CriarDespesaCartao::executar($userId, $item->cartao, [
                'accrual_date' => $item->data->toDateString(),
                'amount' => $item->valor_centavos / 100,
                'type' => $item->tipoLancamento()->value,
                'installment_total' => $item->parcelas(),
                'parcelas' => array_map(fn (int $v) => ['amount' => $v / 100], $valores),
                'category_id' => $item->category_id,
                'budget_id' => $item->budget_id,
                'description' => $item->descricao,
            ])['transacoes']->pluck('id')->all();
        }

        $comum = [
            'account_id' => $item->account_id,
            'category_id' => $item->category_id,
            'budget_id' => $item->budget_id,
            'type' => $item->tipoLancamento()->value,
            'description' => $item->descricao,
            'accrual_date' => $dados['competencia'] ?? $item->data->toDateString(),
        ];
        $parcelas = array_map(fn (array $m) => [
            'amount' => $m['valor_centavos'] / 100,
            'status' => $m['pago'] ? TransactionStatus::PAID->value : TransactionStatus::PENDING->value,
            'date' => $m['pago'] ? $m['data']->toDateString() : null,
            'due_date' => $m['data']->toDateString(),
        ], PlanoDoItem::movimentos($item));

        if ($item->parcelas() > 1) {
            $grupo = CriarTransacaoParcelada::executar($userId, [
                ...$comum, 'installment_total' => $item->parcelas(), 'parcelas' => $parcelas,
            ]);

            return Transacao::where('installment_group', $grupo)->pluck('id')->all();
        }

        $unica = $parcelas[0];

        // À vista: pago leva só a data (o vencimento, se informado); pendente leva só o vencimento.
        if ($unica['date'] !== null) {
            $unica['due_date'] = $dados['vencimento'] ?? null;
        }

        return [Transacao::create([...$comum, ...$unica, 'user_id' => $userId])->id];
    }
}
