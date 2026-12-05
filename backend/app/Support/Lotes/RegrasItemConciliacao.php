<?php

namespace App\Support\Lotes;

use App\Actions\Conciliacao\RazaoDaConciliacao;
use App\Enums\OrigemItemConciliacao;
use App\Models\Conciliacao;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Support\Agente\Dinheiro;
use App\Support\Agente\ErroAgente;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Uma proposta de resolução da conciliação. Valor, data e tipo vêm sempre da linha do extrato (ou do
 * lançamento que está só no app): o que for enviado nesses campos é ignorado.
 */
class RegrasItemConciliacao
{
    private const NAO_SE_APLICAM = [
        'conta_id', 'cartao_id', 'parcelas', 'pago', 'parcelas_pagas', 'vencimento', 'competencia',
        'valores_parcelas_centavos', 'modo_centavos', 'credito', 'parcela_atual', 'parcelas_total', 'lancamento_id',
    ];

    public static function colunas(LoteAgente $lote, string $ref, array $entrada): array
    {
        $conciliacao = $lote->conciliacao()->first();

        if (!$conciliacao || $conciliacao->isFinalizada()) {
            self::recusar($ref, ['conciliacao' => ['A conciliação deste lote foi excluída ou já está finalizada.']]);
        }

        $acao = $entrada['acao'] ?? null;
        $eh = fn (string ...$acoes) => in_array($acao, $acoes, true);
        $deLinha = $eh(...ItemLoteAgente::ACOES_DE_LINHA);
        $daqui = fn (string $tabela) => Rule::exists($tabela, 'id')->where('user_id', $lote->user_id);

        $validador = Validator::make($entrada, [
            'acao' => ['required', Rule::in(ItemLoteAgente::ACOES_CONCILIACAO)],
            'descricao' => ['nullable', 'string', 'max:255'],
            'linha_id' => $deLinha ? ['required', 'integer', Rule::exists('reconciliation_items', 'id')
                ->where('reconciliation_id', $conciliacao->id)->where('source', OrigemItemConciliacao::EXTRATO->value)] : ['prohibited'],
            'chave' => $eh(ItemLoteAgente::VINCULAR, ...ItemLoteAgente::ACOES_SO_NO_APP)
                ? ['required', 'string', 'max:64', 'regex:/^(t:\d+|f:\d+:\d{4}-\d{2}-\d{2})$/'] : ['prohibited'],
            'ajustar_valor' => $eh(ItemLoteAgente::VINCULAR) ? ['nullable', 'boolean'] : ['prohibited'],
            'ajustar_data' => $eh(ItemLoteAgente::VINCULAR) ? ['nullable', 'boolean'] : ['prohibited'],
            'fatura_id' => $eh(ItemLoteAgente::PAGAR_FATURA) ? ['required', 'integer', $daqui('invoices')] : ['prohibited'],
            'conta_destino_id' => $eh(ItemLoteAgente::TRANSFERIR)
                ? ['required', 'integer', Rule::notIn([$conciliacao->account_id]), $daqui('accounts')] : ['prohibited'],
            'category_id' => $eh(ItemLoteAgente::LANCAR, ItemLoteAgente::PAGAR_FATURA) ? ['nullable', 'integer', $daqui('categories')] : ['prohibited'],
            'budget_id' => $eh(ItemLoteAgente::LANCAR) ? ['nullable', 'integer', $daqui('budgets')] : ['prohibited'],
            'nota' => match (true) {
                $eh(ItemLoteAgente::IGNORAR_LINHA, ItemLoteAgente::MANTER_SO_APP) => ['required', 'string', 'max:500'],
                $eh(ItemLoteAgente::ADIAR) => ['nullable', 'string', 'max:500'],
                default => ['prohibited'],
            },
            ...array_fill_keys([...self::NAO_SE_APLICAM, ...RegrasItemLote::SO_CONTRATOS], ['prohibited']),
        ], [
            'prohibited' => 'O campo :attribute não se aplica a este item.',
            'nota.required' => 'Informe em nota o motivo dado pelo usuário.',
            'conta_destino_id.not_in' => 'Escolha a outra conta da transferência, não a desta conciliação.',
        ]);

        if ($validador->fails()) {
            self::recusar($ref, $validador->errors()->toArray());
        }

        $alvo = $deLinha ? self::linha($conciliacao, (int) $entrada['linha_id']) : self::entrada($conciliacao, $ref, $entrada['chave']);

        $dados = array_filter([
            'linha_id' => $deLinha ? (int) $entrada['linha_id'] : null,
            'chave' => $entrada['chave'] ?? null,
            'ajustar_valor' => !empty($entrada['ajustar_valor']) ? true : null,
            'ajustar_data' => !empty($entrada['ajustar_data']) ? true : null,
            'fatura_id' => isset($entrada['fatura_id']) ? (int) $entrada['fatura_id'] : null,
            'nota' => trim((string) ($entrada['nota'] ?? '')) ?: null,
            'tipo' => $alvo['tipo'],
        ], fn ($valor) => $valor !== null);
        ksort($dados);

        return [
            'acao' => $acao,
            'descricao' => mb_substr(trim((string) ($entrada['descricao'] ?? '')) ?: $alvo['descricao'], 0, 255),
            'valor_centavos' => $alvo['valor_centavos'],
            'data' => $alvo['data'],
            'account_id' => null,
            'card_id' => null,
            'to_account_id' => isset($entrada['conta_destino_id']) ? (int) $entrada['conta_destino_id'] : null,
            'category_id' => isset($entrada['category_id']) ? (int) $entrada['category_id'] : null,
            'budget_id' => isset($entrada['budget_id']) ? (int) $entrada['budget_id'] : null,
            'dados' => $dados,
            'origem' => null,
        ];
    }

    private static function linha(Conciliacao $conciliacao, int $id): array
    {
        $linha = $conciliacao->itens()->findOrFail($id);

        return [
            'tipo' => $linha->type->value, 'descricao' => (string) $linha->description,
            'valor_centavos' => Dinheiro::centavos($linha->amount), 'data' => $linha->transaction_date->toDateString(),
        ];
    }

    private static function entrada(Conciliacao $conciliacao, string $ref, string $chave): array
    {
        $entrada = RazaoDaConciliacao::entradas($conciliacao)->firstWhere('chave', $chave);

        if (!$entrada) {
            self::recusar($ref, ['chave' => ['Não há lançamento com essa chave no período da conciliação.']]);
        }

        return [
            'tipo' => $entrada->tipo->value, 'descricao' => $entrada->descricao,
            'valor_centavos' => Dinheiro::centavos(abs($entrada->valor)), 'data' => $entrada->data->toDateString(),
        ];
    }

    private static function recusar(string $ref, array $erros): never
    {
        throw new ErroAgente('ITEM_INVALIDO', "Item {$ref}: " . reset($erros)[0], 422, ['ref' => $ref, 'erros' => $erros]);
    }
}
