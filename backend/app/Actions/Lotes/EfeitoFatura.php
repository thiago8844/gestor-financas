<?php

namespace App\Actions\Lotes;

use App\Enums\TipoTransferencia;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Models\Transferencia;
use App\Support\Agente\Dinheiro;

class EfeitoFatura
{
    /**
     * As duas conferências, em centavos, e o que efetivar causaria. Só calcula.
     *
     *  - documento: lançáveis − estornos + saldo anterior − pagamentos = total impresso (leitura completa?);
     *  - app: total da fatura no app depois de efetivar = total impresso.
     */
    public static function executar(LoteAgente $lote): array
    {
        $itens = $lote->itens()->get();
        $fatura = $lote->faturaNoApp();
        $resumo = $fatura?->resumoValores();
        [, $soNoApp] = AnalisarFatura::executar($lote, $itens);

        $assinado = fn (ItemLoteAgente $i) => $i->tipoLancamento() === TransactionType::INCOME ? -$i->valor_centavos : $i->valor_centavos;
        $soma = fn (array $acoes) => (int) $itens->whereIn('acao', $acoes)->sum('valor_centavos');

        $lancaveis = $soma([...array_diff(ItemLoteAgente::LANCAVEIS_FATURA, [ItemLoteAgente::ESTORNO]), ItemLoteAgente::PREENCHER_VALOR]);
        $estornos = $soma([ItemLoteAgente::ESTORNO]);
        $saldoAnterior = $soma([ItemLoteAgente::SALDO_ANTERIOR]);
        $pagamentos = $soma([ItemLoteAgente::PAGAMENTO]);
        $calculado = $lancaveis - $estornos + $saldoAnterior - $pagamentos;

        $selecionados = $itens->where('selecionada', true)->whereNotIn('acao', ItemLoteAgente::SO_CONFERENCIA);
        $aLancar = (int) $selecionados->sum($assinado);
        $atual = Dinheiro::centavos($resumo['total'] ?? 0);
        $informado = $lote->total_informado_centavos;

        $futuras = [];

        foreach ($selecionados->where('acao', ItemLoteAgente::PARCELA) as $item) {
            for ($n = 1; $n <= $item->dados['parcelas_total'] - $item->dados['parcela_atual']; $n++) {
                $mes = $lote->mes_referencia->copy()->addMonthsNoOverflow($n)->format('Y-m');
                $futuras[$mes] = ($futuras[$mes] ?? 0) + $item->valor_centavos;
            }
        }

        ksort($futuras);

        return [
            'fatura' => [
                'mes' => $lote->mes_referencia->format('Y-m'),
                'existe' => $fatura !== null,
                'vencimento' => $fatura?->due_date->toDateString(),
                'fechamento' => $fatura?->closing_date->toDateString(),
                'paga' => (bool) ($resumo && $resumo['paga'] && $resumo['pago'] != 0),
                'total_app_atual_centavos' => $atual,
                'total_a_lancar_centavos' => $aLancar,
                'total_app_depois_centavos' => $atual + $aLancar,
                'total_informado_centavos' => $informado,
                'diferenca_centavos' => $informado - ($atual + $aLancar),
            ],
            'conferencia_documento' => [
                'lancaveis_centavos' => $lancaveis,
                'estornos_centavos' => $estornos,
                'saldo_anterior_centavos' => $saldoAnterior,
                'pagamentos_centavos' => $pagamentos,
                'calculado_centavos' => $calculado,
                'diferenca_centavos' => $informado - $calculado,
            ],
            'so_no_app' => $soNoApp->map(fn (Transacao $t) => [
                'id' => $t->id,
                'data' => $t->accrual_date->toDateString(),
                'descricao' => $t->description,
                'valor_centavos' => $t->amount === null ? null : Dinheiro::centavos($t->type === TransactionType::INCOME ? -$t->amount : $t->amount),
            ])->all(),
            'parcelas_futuras' => collect($futuras)->map(fn (int $valor, string $mes) => ['fatura' => $mes, 'valor_centavos' => $valor])->values()->all(),
            ...self::efeitoEmFaturaPaga($lote, $aLancar),
        ];
    }

    public static function fecha(array $efeito): bool
    {
        return $efeito['fatura']['diferenca_centavos'] === 0 && $efeito['conferencia_documento']['diferenca_centavos'] === 0;
    }

    /** Lançar em fatura paga mexe no saldo da conta, ou no saldo levado para a próxima (pagamento parcial). */
    private static function efeitoEmFaturaPaga(LoteAgente $lote, int $aLancar): array
    {
        $fatura = $lote->faturaNoApp();
        $data = $fatura?->dataUltimoPagamento();

        if (!$data || !$fatura->resumoValores()['paga'] || $aLancar === 0) {
            return ['contas' => [], 'avisos' => []];
        }

        $rolagem = Transferencia::where('source_invoice_id', $fatura->id)
            ->where('kind', TipoTransferencia::FATURA->value)->with('transacoes')->latest('id')->first();
        $debito = $rolagem?->transacoes->firstWhere('type', TransactionType::EXPENSE);

        if ($debito?->status === TransactionStatus::PENDING && Dinheiro::centavos($rolagem->amount) + $aLancar >= 1) {
            return ['contas' => [], 'avisos' => ['A fatura foi paga em parte: o ajuste vai para o saldo levado à próxima fatura.']];
        }

        $conta = $fatura->parcelas()->first()?->conta ?? $fatura->cartao->conta;
        $saldo = Dinheiro::centavos($conta->saldo);

        return [
            'contas' => [[
                'conta_id' => $conta->id, 'conta' => $conta->name,
                'saldo_atual_centavos' => $saldo, 'saldo_depois_centavos' => $saldo - $aLancar,
            ]],
            'avisos' => ['A fatura já está paga: os lançamentos nascem pagos em ' . \Carbon\Carbon::parse($data)->format('d/m/Y') . ' e mudam o saldo da conta.'],
        ];
    }
}
