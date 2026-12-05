<?php

namespace App\Support\Lotes;

use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Support\Agente\ErroAgente;
use App\Support\DividirParcelas;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * O que cada ação de um lote aceita. Valem as mesmas regras na criação, na edição (agente ou tela)
 * e de novo na hora de efetivar.
 */
class RegrasItemLote
{
    /** Campos de entrada de um item. */
    public const CAMPOS = [
        'acao', 'descricao', 'valor_centavos', 'data', 'conta_id', 'cartao_id', 'conta_destino_id', 'category_id',
        'budget_id', 'origem', 'pago', 'vencimento', 'competencia', 'parcelas', 'parcelas_pagas',
        'valores_parcelas_centavos', 'modo_centavos', 'credito', 'leitura_incerta',
        'parcela_atual', 'parcelas_total', 'lancamento_id',
        'linha_id', 'chave', 'ajustar_valor', 'ajustar_data', 'fatura_id', 'nota',
        ...self::SO_CONTRATOS,
    ];

    /** Campos que só existem em recorrências e empréstimos. */
    public const SO_CONTRATOS = [
        'recorrencia_id', 'emprestimo_id', 'natureza', 'sem_valor', 'frequencia', 'intervalo', 'dias_semana',
        'dia_mes', 'mes', 'data_inicio', 'data_fim', 'sem_data_fim', 'retroativo', 'lancamento_ids',
        'nova_descricao', 'direcao', 'contraparte', 'tipo_juros', 'taxa', 'periodo_taxa', 'modalidade',
        'primeiro_vencimento', 'dia_vencimento', 'ajuste_vencimento', 'carencia', 'parcelas_livres',
        'movimentar_conta', 'observacoes', 'parcela', 'modo',
    ];

    /** Campos que só existem em propostas de conciliação. */
    public const SO_CONCILIACAO = ['linha_id', 'chave', 'ajustar_valor', 'ajustar_data', 'fatura_id', 'nota'];

    /** Mudar um destes refaz a análise de duplicatas da linha. */
    public const CAMPOS_FINANCEIROS = [
        'acao', 'valor_centavos', 'data', 'account_id', 'card_id', 'to_account_id', 'dados',
    ];

    /**
     * Valida o item inteiro e devolve os valores das colunas.
     *
     * @param array<string, mixed> $entrada
     * @return array<string, mixed>
     */
    public static function colunas(LoteAgente $lote, string $ref, array $entrada): array
    {
        if ($lote->ehFatura()) {
            return RegrasItemFatura::colunas($lote, $ref, $entrada);
        }

        if ($lote->ehConciliacao()) {
            return RegrasItemConciliacao::colunas($lote, $ref, $entrada);
        }

        if ($lote->ehContratos()) {
            return RegrasItemContratos::colunas($lote, $ref, $entrada);
        }

        $userId = $lote->user_id;
        $acao = $entrada['acao'] ?? null;
        $cartao = $acao === ItemLoteAgente::DESPESA_CARTAO;
        $transferencia = $acao === ItemLoteAgente::TRANSFERENCIA;
        $simples = in_array($acao, [ItemLoteAgente::DESPESA, ItemLoteAgente::RECEITA], true);
        $parcelas = (int) ($entrada['parcelas'] ?? 1);
        $daqui = fn (string $tabela) => Rule::exists($tabela, 'id')->where('user_id', $userId);

        $validador = Validator::make($entrada, [
            'acao' => ['required', Rule::in(ItemLoteAgente::ACOES)],
            'descricao' => ['required', 'string', 'max:255'],
            'valor_centavos' => ['required', 'integer', 'min:' . max(1, $parcelas), 'max:99999999999'],
            'data' => ['required', 'date_format:Y-m-d'],
            'conta_id' => $cartao ? ['prohibited'] : ['required', 'integer', $daqui('accounts')],
            'cartao_id' => $cartao ? ['required', 'integer', $daqui('cards')] : ['prohibited'],
            'conta_destino_id' => $transferencia
                ? ['required', 'integer', 'different:conta_id', $daqui('accounts')]
                : ['prohibited'],
            'category_id' => $transferencia ? ['prohibited'] : ['nullable', 'integer', $daqui('categories')],
            'budget_id' => $transferencia || ($entrada['credito'] ?? false) ? ['prohibited'] : ['nullable', 'integer', $daqui('budgets')],
            'parcelas' => $transferencia ? ['prohibited'] : ['nullable', 'integer', 'min:1', $entrada['credito'] ?? false ? 'max:1' : 'max:60'],
            'pago' => match (true) {
                $simples && $parcelas === 1 => ['required', 'boolean'],
                $transferencia => ['nullable', 'boolean', 'in:1'],
                default => ['prohibited'],
            },
            'parcelas_pagas' => $simples && $parcelas > 1 ? ['nullable', 'integer', 'min:0', "max:{$parcelas}"] : ['prohibited'],
            'vencimento' => $simples ? ['nullable', 'date_format:Y-m-d'] : ['prohibited'],
            'competencia' => $simples ? ['nullable', 'date_format:Y-m-d'] : ['prohibited'],
            'valores_parcelas_centavos' => $parcelas > 1 ? ['nullable', 'array', "size:{$parcelas}"] : ['prohibited'],
            'valores_parcelas_centavos.*' => ['integer', 'min:1'],
            'modo_centavos' => $parcelas > 1 ? ['nullable', Rule::in(DividirParcelas::MODOS)] : ['prohibited'],
            'credito' => $cartao ? ['nullable', 'boolean'] : ['prohibited'],
            'leitura_incerta' => ['nullable', 'boolean'],
            'parcela_atual' => ['prohibited'],
            'parcelas_total' => ['prohibited'],
            'lancamento_id' => ['prohibited'],
            ...array_fill_keys([...self::SO_CONCILIACAO, ...self::SO_CONTRATOS], ['prohibited']),
            'origem' => ['nullable', 'array:pagina,linha'],
            'origem.pagina' => ['nullable', 'integer', 'min:1'],
            'origem.linha' => ['nullable', 'integer', 'min:1'],
        ], [
            'prohibited' => 'O campo :attribute não se aplica a este item.',
            'pago.in' => 'Transferência é sempre realizada: não envie pago falso.',
            'conta_destino_id.different' => 'A conta de destino deve ser diferente da conta de origem.',
        ]);

        $validador->after(function ($validador) use ($entrada) {
            $valores = $entrada['valores_parcelas_centavos'] ?? null;

            if (is_array($valores) && $validador->errors()->isEmpty() && array_sum($valores) !== (int) $entrada['valor_centavos']) {
                $validador->errors()->add('valores_parcelas_centavos', 'A soma das parcelas não confere com o valor total.');
            }
        });

        if ($validador->fails()) {
            throw new ErroAgente('ITEM_INVALIDO', "Item {$ref}: {$validador->errors()->first()}", 422, [
                'ref' => $ref,
                'erros' => $validador->errors()->toArray(),
            ]);
        }

        // Só o que foge do padrão é guardado, para que reenviar o mesmo item não conte como mudança.
        $dados = array_filter([
            'parcelas' => $parcelas > 1 ? $parcelas : null,
            'pago' => $simples && $parcelas === 1 ? filter_var($entrada['pago'], FILTER_VALIDATE_BOOLEAN) : null,
            'parcelas_pagas' => (int) ($entrada['parcelas_pagas'] ?? 0) ?: null,
            'vencimento' => $entrada['vencimento'] ?? null,
            'competencia' => $entrada['competencia'] ?? null,
            'valores_parcelas_centavos' => isset($entrada['valores_parcelas_centavos'])
                ? array_map('intval', array_values($entrada['valores_parcelas_centavos']))
                : null,
            'modo_centavos' => $entrada['modo_centavos'] ?? null,
            'credito' => !empty($entrada['credito']) ? true : null,
            'leitura_incerta' => !empty($entrada['leitura_incerta']) ? true : null,
        ], fn ($valor) => $valor !== null);
        ksort($dados);

        $inteiro = fn (string $campo) => isset($entrada[$campo]) ? (int) $entrada[$campo] : null;

        return [
            'acao' => $acao,
            'descricao' => trim($entrada['descricao']),
            'valor_centavos' => (int) $entrada['valor_centavos'],
            'data' => $entrada['data'],
            'account_id' => $inteiro('conta_id'),
            'card_id' => $inteiro('cartao_id'),
            'to_account_id' => $inteiro('conta_destino_id'),
            'category_id' => $inteiro('category_id'),
            'budget_id' => $inteiro('budget_id'),
            'dados' => $dados ?: null,
            'origem' => $entrada['origem'] ?? null,
        ];
    }
}
