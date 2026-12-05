<?php

namespace App\Actions\Lotes;

use App\Models\Conta;
use App\Models\Emprestimo;
use App\Models\EmprestimoParcela;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\RecorrenciaTransacao;
use App\Models\Transacao;
use App\Support\Agente\Dinheiro;
use App\Support\Agente\ErroAgente;
use App\Support\Lotes\AgendaRecorrencia;
use App\Support\Lotes\Ensaio;
use App\Support\Lotes\RetratoContrato;
use DomainException;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * O que vai acontecer com recorrências, empréstimos e saldos: os itens são aplicados de verdade e
 * desfeitos em seguida. Nada fica gravado.
 */
class EfeitoContratos
{
    private const PARCELAS_MOSTRADAS = 12;
    private const OCORRENCIAS_MOSTRADAS = 6;

    public static function executar(LoteAgente $lote): array
    {
        return Ensaio::executar(function () use ($lote) {
            $contas = Conta::where('user_id', $lote->user_id)->orderBy('name')->get();
            $saldos = $contas->mapWithKeys(fn (Conta $c) => [$c->id => Dinheiro::centavos($c->saldo)]);
            $operacoes = [];
            $criados = [];
            $apagados = 0;

            foreach ($lote->itens()->where('selecionada', true)->get() as $item) {
                try {
                    $feito = ExecutarContrato::executar($lote, $item);
                } catch (DomainException|InvalidArgumentException|ErroAgente $erro) {
                    $operacoes[] = ['ref' => $item->ref, 'ok' => false, 'texto' => $erro->getMessage()];
                    continue;
                }

                $criados = [...$criados, ...$feito['criados']];
                $apagados += $feito['apagados'];
                $operacoes[] = ['ref' => $item->ref, 'ok' => true, 'texto' => $feito['texto'], ...self::depois($feito['tipo'], $feito['id'])];
            }

            $lancamentos = Transacao::with('cartao:id,name', 'fatura')->whereKey($criados)->get();

            return [
                'operacoes' => $operacoes,
                'lancamentos_criados' => $lancamentos->count(),
                'lancamentos_apagados' => $apagados,
                'contas' => self::contas($contas, $saldos, $lancamentos),
                'cartoes' => self::cartoes($lancamentos),
                'avisos' => $apagados ? ["{$apagados} lançamento(s) existente(s) serão apagados."] : [],
            ];
        });
    }

    /** Como o contrato fica depois daquele item. */
    private static function depois(string $tipo, int $id): array
    {
        if ($tipo === RetratoContrato::RECORRENCIA) {
            $recorrencia = RecorrenciaTransacao::find($id);
            $datas = $recorrencia->active
                ? AgendaRecorrencia::datas($recorrencia, $recorrencia->next_run_date, fn () => true, self::OCORRENCIAS_MOSTRADAS)
                : [];

            return ['proximas_ocorrencias' => array_map(fn ($d) => $d->toDateString(), $datas)];
        }

        $emprestimo = Emprestimo::with(['parcelas', 'ajustes'])->find($id);
        $abertas = $emprestimo->parcelas->filter(fn (EmprestimoParcela $p) => $p->emAberto())->values();
        $parcela = fn (EmprestimoParcela $p) => [
            'numero' => $p->number, 'vencimento' => $p->due_date->toDateString(),
            'principal_centavos' => Dinheiro::centavos($p->principal_amount), 'juros_centavos' => Dinheiro::centavos($p->interest_amount),
            'valor_centavos' => Dinheiro::centavos($p->restante()),
        ];

        return ['cronograma' => [
            'situacao' => $emprestimo->status->value,
            'prazo_aberto' => $emprestimo->prazoAberto(),
            'saldo_devedor_centavos' => Dinheiro::centavos($emprestimo->saldoPrincipal()),
            'parcelas_abertas' => $abertas->count(),
            'a_pagar_centavos' => Dinheiro::centavos($abertas->sum(fn (EmprestimoParcela $p) => $p->restante())),
            'juros_a_pagar_centavos' => Dinheiro::centavos($abertas->sum(fn (EmprestimoParcela $p) => (float) $p->interest_amount)),
            'proximas' => $abertas->take(self::PARCELAS_MOSTRADAS)->map($parcela)->values()->all(),
            'ultima' => $abertas->count() > self::PARCELAS_MOSTRADAS ? $parcela($abertas->last()) : null,
        ]];
    }

    /** Mesmo formato dos lotes avulsos. Entram só as contas que o lote mexe. */
    private static function contas(Collection $contas, Collection $saldos, Collection $lancamentos): array
    {
        return $contas->map(function (Conta $conta) use ($saldos, $lancamentos) {
            $daqui = $lancamentos->where('account_id', $conta->id)->whereNull('card_id');
            $soma = fn (string $tipo, string $status) => Dinheiro::centavos(
                $daqui->filter(fn (Transacao $t) => $t->type->value === $tipo && $t->status->value === $status)->sum('amount')
            );
            $depois = Dinheiro::centavos($conta->saldo);

            if ($daqui->isEmpty() && $depois === $saldos[$conta->id]) {
                return null;
            }

            return [
                'conta_id' => $conta->id,
                'conta' => $conta->name,
                'entradas_centavos' => $soma('INCOME', 'PAID'),
                'saidas_centavos' => $soma('EXPENSE', 'PAID'),
                'a_receber_centavos' => $soma('INCOME', 'PENDING'),
                'a_pagar_centavos' => $soma('EXPENSE', 'PENDING'),
                'saldo_atual_centavos' => $saldos[$conta->id],
                'saldo_depois_centavos' => $depois,
            ];
        })->filter()->values()->all();
    }

    private static function cartoes(Collection $lancamentos): array
    {
        return $lancamentos->filter(fn (Transacao $t) => $t->card_id && $t->fatura)
            ->groupBy('invoice_id')
            ->map(fn (Collection $g) => [
                'cartao_id' => $g->first()->card_id,
                'cartao' => $g->first()->cartao?->name,
                'fatura' => $g->first()->fatura->reference_month->format('Y-m'),
                'valor_centavos' => Dinheiro::centavos($g->sum('amount')),
            ])
            ->sortBy(['cartao', 'fatura'])->values()->all();
    }
}
