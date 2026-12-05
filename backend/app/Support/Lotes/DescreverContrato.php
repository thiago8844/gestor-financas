<?php

namespace App\Support\Lotes;

use App\Models\Emprestimo;
use App\Models\ItemLoteAgente as Acao;
use App\Models\RecorrenciaTransacao;

/** Um item de recorrência ou empréstimo em frases, para o usuário conferir na tela e na conversa. */
final class DescreverContrato
{
    private const DIAS = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
    private const MODALIDADES = [
        'PRICE' => 'parcelas fixas (Price)', 'SAC' => 'amortização constante (SAC)', 'JUROS_PERIODICOS' => 'juros periódicos',
        'PAGAMENTO_UNICO' => 'pagamento único', 'LIVRE' => 'parcelas livres',
    ];
    private const PERIODOS = ['DIA' => 'dia', 'MES' => 'mês', 'ANO' => 'ano'];

    public static function reais(float|string|null $valor): string
    {
        return 'R$ ' . number_format((float) $valor, 2, ',', '.');
    }

    /** @return string[] */
    public static function linhas(Acao $item): array
    {
        $e = array_filter($item->paraEntrada(), fn ($v) => $v !== null);
        $data = fn (string $iso) => implode('/', array_reverse(explode('-', $iso)));
        $linhas = [];

        if (isset($e['recorrencia_id'])) {
            $r = RecorrenciaTransacao::find($e['recorrencia_id']);
            $linhas[] = $r ? "Recorrência: {$r->description} (" . ($r->amount === null ? 'sem valor fixo' : self::reais($r->amount)) . ')' : 'Recorrência removida';
        }

        if (isset($e['emprestimo_id'])) {
            $emp = Emprestimo::find($e['emprestimo_id']);
            $linhas[] = $emp ? "Empréstimo com {$emp->counterparty} de " . self::reais($emp->principal) : 'Empréstimo removido';
        }

        if (isset($e['natureza'])) {
            $linhas[] = ($e['natureza'] === 'RECEITA' ? 'Receita' : 'Despesa')
                . (isset($e['valor_centavos']) ? '' : ($item->acao === Acao::CRIAR_RECORRENCIA ? ' sem valor fixo' : ''));
        }

        if (isset($e['direcao'])) {
            $linhas[] = $e['direcao'] === 'TOMADO' ? "Eu devo a {$e['contraparte']}" : "{$e['contraparte']} me deve";
        } elseif (isset($e['contraparte'])) {
            $linhas[] = "Novo nome: {$e['contraparte']}";
        }

        if (isset($e['modalidade'])) {
            $juros = $e['tipo_juros'] === 'SEM_JUROS' ? 'sem juros'
                : str_replace('.', ',', (string) $e['taxa']) . '% ao ' . self::PERIODOS[$e['periodo_taxa'] ?? 'MES'] . ' (' . mb_strtolower($e['tipo_juros']) . ')';
            $linhas[] = ucfirst(self::MODALIDADES[$e['modalidade']]) . ", {$juros}";
            $prazo = isset($e['parcelas']) ? "{$e['parcelas']} parcela(s)" : ($e['modalidade'] === 'JUROS_PERIODICOS' ? 'prazo em aberto' : null);
            $linhas[] = implode(', ', array_filter([
                $prazo, isset($e['primeiro_vencimento']) ? "1º vencimento {$data($e['primeiro_vencimento'])}" : null,
                mb_strtolower($e['frequencia'] ?? 'MENSAL'),
            ]));
        } elseif (isset($e['frequencia'])) {
            $linhas[] = 'Frequência: ' . mb_strtolower($e['frequencia']) . (($e['intervalo'] ?? 1) > 1 ? " (a cada {$e['intervalo']})" : '');
        }

        if (isset($e['dias_semana'])) {
            $linhas[] = 'Dias: ' . implode(', ', array_map(fn ($d) => self::DIAS[$d], $e['dias_semana']));
        }

        if (isset($e['dia_mes'])) {
            $linhas[] = "Dia {$e['dia_mes']}" . (isset($e['mes']) ? " do mês {$e['mes']}" : '');
        }

        $rotuloData = match ($item->acao) {
            Acao::CRIAR_RECORRENCIA => 'Começa em',
            Acao::LANCAR_RECORRENCIA => 'Lança as ocorrências até',
            Acao::CRIAR_EMPRESTIMO, Acao::REFAZER_EMPRESTIMO => 'Contratado em',
            Acao::BAIXAR_PARCELA => 'Pago em',
            Acao::AMORTIZAR, Acao::AUMENTAR => 'Em',
            Acao::ENCERRAR_EMPRESTIMO => 'Encerra em',
            default => null,
        };

        if ($rotuloData) {
            $linhas[] = "{$rotuloData} {$data($e['data'])}";
        }

        foreach (['data_inicio' => 'Novo início', 'data_fim' => 'Termina em'] as $campo => $rotulo) {
            if (isset($e[$campo])) {
                $linhas[] = "{$rotulo} {$data($e[$campo])}";
            }
        }

        $linhas = [...$linhas, ...array_filter([
            isset($e['parcela']) ? "Parcela nº {$e['parcela']}" : null,
            $item->conta ? "Conta: {$item->conta->name}" : null,
            $item->cartao ? "Cartão: {$item->cartao->name}" : null,
            $item->categoria ? "Categoria: {$item->categoria->name}" : null,
            isset($e['pago']) ? match (true) {
                $item->acao === Acao::LANCAR_RECORRENCIA => $e['pago'] ? 'Entra como paga/recebida' : 'Entra como pendente',
                (bool) $e['pago'] => 'Cada ocorrência nasce paga/recebida',
                default => 'Cada ocorrência nasce pendente',
            } : null,
            isset($e['retroativo']) ? ($e['retroativo'] ? 'Lança as ocorrências atrasadas ao efetivar' : 'Não lança ocorrências anteriores a hoje') : null,
            !empty($e['sem_valor']) ? 'Passa a não ter valor fixo' : null,
            !empty($e['sem_data_fim']) ? 'Deixa de ter data final' : null,
            isset($e['nova_descricao']) ? "Nova descrição: {$e['nova_descricao']}" : null,
            isset($e['movimentar_conta']) ? ($e['movimentar_conta'] ? 'O valor entra ou sai da conta' : 'Não movimenta a conta') : null,
            !empty($e['parcelas_pagas']) ? "{$e['parcelas_pagas']} parcela(s) já paga(s), baixadas nos vencimentos" : null,
            !empty($e['carencia']) ? "Carência de {$e['carencia']} parcela(s)" : null,
            isset($e['modo']) ? ($e['modo'] === 'MANTER_PARCELA' ? 'Mantém o valor da parcela' : 'Mantém o prazo') : null,
            isset($e['parcelas']) && !isset($e['modalidade']) ? "Refaz em {$e['parcelas']} parcela(s)" : null,
            isset($e['lancamento_ids']) ? 'Vincula ' . count($e['lancamento_ids']) . ' lançamento(s) existente(s)' : null,
            isset($e['observacoes']) ? "Observações: {$e['observacoes']}" : null,
            isset($e['nota']) ? "Motivo: {$e['nota']}" : null,
        ])];

        return array_values(array_filter($linhas));
    }
}
