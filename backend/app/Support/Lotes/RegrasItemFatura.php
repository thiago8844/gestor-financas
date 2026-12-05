<?php

namespace App\Support\Lotes;

use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Support\Agente\ErroAgente;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** O que cada linha de uma fatura aceita. O cartão é sempre o do lote. */
class RegrasItemFatura
{
    /** Campos que só existem em lotes de lançamentos avulsos. */
    private const SO_AVULSO = [
        'conta_id', 'conta_destino_id', 'parcelas', 'pago', 'parcelas_pagas', 'vencimento', 'competencia',
        'valores_parcelas_centavos', 'modo_centavos', 'credito',
    ];

    public static function colunas(LoteAgente $lote, string $ref, array $entrada): array
    {
        $acao = $entrada['acao'] ?? null;
        $parcela = $acao === ItemLoteAgente::PARCELA;
        $preencher = $acao === ItemLoteAgente::PREENCHER_VALOR;
        $classificavel = in_array($acao, ItemLoteAgente::LANCAVEIS_FATURA, true);
        $daqui = fn (string $tabela) => Rule::exists($tabela, 'id')->where('user_id', $lote->user_id);

        $validador = Validator::make($entrada, [
            'acao' => ['required', Rule::in(ItemLoteAgente::ACOES_FATURA)],
            'descricao' => ['required', 'string', 'max:255'],
            'valor_centavos' => ['required', 'integer', 'min:1', 'max:99999999999'],
            'data' => ['required', 'date_format:Y-m-d'],
            'cartao_id' => ['nullable', Rule::in([$lote->card_id])],
            'category_id' => $classificavel ? ['nullable', 'integer', $daqui('categories')] : ['prohibited'],
            'budget_id' => $classificavel && $acao !== ItemLoteAgente::ESTORNO ? ['nullable', 'integer', $daqui('budgets')] : ['prohibited'],
            'parcelas_total' => $parcela ? ['required', 'integer', 'min:2', 'max:60'] : ['prohibited'],
            'parcela_atual' => $parcela ? ['required', 'integer', 'min:1', 'lte:parcelas_total'] : ['prohibited'],
            'lancamento_id' => $preencher ? ['required', 'integer'] : ['prohibited'],
            'leitura_incerta' => ['nullable', 'boolean'],
            'origem' => ['nullable', 'array:pagina,linha'],
            'origem.pagina' => ['nullable', 'integer', 'min:1'],
            'origem.linha' => ['nullable', 'integer', 'min:1'],
            ...array_fill_keys([...self::SO_AVULSO, ...RegrasItemLote::SO_CONCILIACAO, ...RegrasItemLote::SO_CONTRATOS], ['prohibited']),
        ], ['prohibited' => 'O campo :attribute não se aplica a este item.']);

        $validador->after(function ($validador) use ($lote, $entrada, $preencher) {
            if ($preencher && $validador->errors()->isEmpty() && !self::semValor($lote)->whereKey($entrada['lancamento_id'])->exists()) {
                $validador->errors()->add('lancamento_id', 'Não há lançamento sem valor com esse ID nesta fatura.');
            }
        });

        if ($validador->fails()) {
            throw new ErroAgente('ITEM_INVALIDO', "Item {$ref}: {$validador->errors()->first()}", 422, [
                'ref' => $ref,
                'erros' => $validador->errors()->toArray(),
            ]);
        }

        $dados = array_filter([
            'parcela_atual' => $parcela ? (int) $entrada['parcela_atual'] : null,
            'parcelas_total' => $parcela ? (int) $entrada['parcelas_total'] : null,
            'lancamento_id' => $preencher ? (int) $entrada['lancamento_id'] : null,
            'leitura_incerta' => !empty($entrada['leitura_incerta']) ? true : null,
        ], fn ($valor) => $valor !== null);
        ksort($dados);

        return [
            'acao' => $acao,
            'descricao' => trim($entrada['descricao']),
            'valor_centavos' => (int) $entrada['valor_centavos'],
            'data' => $entrada['data'],
            'account_id' => null,
            'card_id' => $lote->card_id,
            'to_account_id' => null,
            'category_id' => isset($entrada['category_id']) ? (int) $entrada['category_id'] : null,
            'budget_id' => isset($entrada['budget_id']) ? (int) $entrada['budget_id'] : null,
            'dados' => $dados ?: null,
            'origem' => $entrada['origem'] ?? null,
        ];
    }

    /** Lançamentos da fatura do lote esperando valor (recorrência de cartão de valor variável). */
    public static function semValor(LoteAgente $lote)
    {
        return Transacao::where('user_id', $lote->user_id)
            ->where('invoice_id', $lote->faturaNoApp()?->id ?? 0)
            ->whereNull('amount');
    }
}
