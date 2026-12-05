<?php

namespace App\Support\Lotes;

use App\Models\Transacao;
use Illuminate\Support\Facades\DB;

/**
 * Fotografia de uma recorrência ou de um empréstimo com tudo o que é dele. Desfazer só vale se nada
 * mudou desde que o lote mexeu, e então devolve as linhas exatamente como estavam.
 */
final class RetratoContrato
{
    public const RECORRENCIA = 'recorrencia';
    public const EMPRESTIMO = 'emprestimo';

    /** @return array{linha: ?array, parcelas: array, ajustes: array, lancamentos: array} */
    public static function capturar(string $tipo, ?int $id): array
    {
        $linhas = fn (string $tabela, string $coluna) => $id === null ? [] : DB::table($tabela)->where($coluna, $id)->orderBy('id')
            ->get()->map(fn (object $l) => (array) $l)->all();
        $emprestimo = $tipo === self::EMPRESTIMO;

        return [
            'linha' => $linhas($emprestimo ? 'loans' : 'recurring_transactions', 'id')[0] ?? null,
            'parcelas' => $emprestimo ? $linhas('loan_installments', 'loan_id') : [],
            'ajustes' => $emprestimo ? $linhas('loan_adjustments', 'loan_id') : [],
            'lancamentos' => $linhas('transactions', $emprestimo ? 'loan_id' : 'recurring_transaction_id'),
        ];
    }

    /** @return int[] lançamentos que o contrato tem depois e não tinha antes */
    public static function criados(array $antes, array $depois): array
    {
        return array_values(array_diff(array_column($depois['lancamentos'], 'id'), array_column($antes['lancamentos'], 'id')));
    }

    /**
     * Numa recorrência, editar um lançamento que só foi vinculado não impede desfazer (basta
     * desvincular); num empréstimo, todo lançamento faz parte do contrato.
     *
     * @param int[] $criados
     */
    public static function impressao(string $tipo, array $retrato, array $criados): string
    {
        $semDatas = fn (?array $l) => $l === null ? null
            : array_map(fn ($v) => (string) $v, array_diff_key($l, array_flip(['created_at', 'updated_at', 'last_generated_at'])));

        $lancamentos = array_map(function (array $l) use ($tipo, $criados, $semDatas) {
            if ($tipo === self::RECORRENCIA && !in_array($l['id'], $criados)) {
                return (string) $l['id'];
            }

            return [(string) $l['id'], ImpressaoLancamento::de((new Transacao())->setRawAttributes($l))];
        }, $retrato['lancamentos']);

        $partes = [
            $semDatas($retrato['linha']), array_map($semDatas, $retrato['parcelas']), array_map($semDatas, $retrato['ajustes']), $lancamentos,
        ];

        return hash('sha256', json_encode(self::ordenar($partes)));
    }

    /** Volta ao retrato de antes. $criados são os lançamentos que a operação gerou: saem. */
    public static function restaurar(string $tipo, int $id, array $antes, array $criados): void
    {
        $emprestimo = $tipo === self::EMPRESTIMO;
        $tabela = $emprestimo ? 'loans' : 'recurring_transactions';

        if (!$emprestimo) {
            Transacao::whereKey($criados)->delete();
            Transacao::where('recurring_transaction_id', $id)
                ->whereNotIn('id', array_column($antes['lancamentos'], 'id'))
                ->update(['recurring_transaction_id' => null]);
            Transacao::whereKey(array_column($antes['lancamentos'], 'id'))->update(['recurring_transaction_id' => $id]);
        } else {
            $sobrando = fn (string $de, string $chave) => DB::table($de)->where('loan_id', $id)
                ->whereNotIn('id', array_column($antes[$chave], 'id'))->delete();

            $sobrando('loan_adjustments', 'ajustes');
            $sobrando('transactions', 'lancamentos');
            $sobrando('loan_installments', 'parcelas');
        }

        if ($antes['linha'] === null) {
            DB::table($tabela)->where('id', $id)->delete();

            return;
        }

        self::repor($tabela, [$antes['linha']]);

        if ($emprestimo) {
            // A ordem importa: lançamento aponta para parcela, ajuste aponta para lançamento.
            self::repor('loan_installments', $antes['parcelas']);
            self::repor('transactions', $antes['lancamentos']);
            self::repor('loan_adjustments', $antes['ajustes']);
        }
    }

    private static function repor(string $tabela, array $linhas): void
    {
        foreach ($linhas as $linha) {
            DB::table($tabela)->updateOrInsert(['id' => $linha['id']], $linha);
        }
    }

    /** O MySQL reordena as chaves do JSON guardado: a impressão não pode depender da ordem. */
    private static function ordenar(array $dados): array
    {
        foreach ($dados as &$valor) {
            if (is_array($valor)) {
                $valor = self::ordenar($valor);
            }
        }

        if (!array_is_list($dados)) {
            ksort($dados);
        }

        return $dados;
    }
}
