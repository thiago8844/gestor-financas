<?php

namespace App\Support\Lotes;

use App\Models\RecorrenciaTransacao;

/**
 * Traduz o vocabulário do agente (português, centavos) para o dos formulários de recorrência e
 * empréstimo, para que as regras sejam as mesmas das telas.
 */
final class ContratoDoAgente
{
    public const NATUREZAS = ['DESPESA' => 'EXPENSE', 'RECEITA' => 'INCOME'];
    public const FREQUENCIAS_RECORRENCIA = ['DIARIA' => 'DAILY', 'SEMANAL' => 'WEEKLY', 'MENSAL' => 'MONTHLY', 'ANUAL' => 'YEARLY'];

    /**
     * A recorrência como ficaria: o que já existe, com o que o item muda por cima.
     *
     * @param array<string, mixed> $campos no formato dos itens de lote
     * @return array<string, mixed> no formato do formulário de recorrência
     */
    public static function recorrencia(array $campos, ?RecorrenciaTransacao $atual = null): array
    {
        $base = $atual ? [
            'account_id' => $atual->card_id ? null : $atual->account_id,
            'card_id' => $atual->card_id,
            'category_id' => $atual->category_id,
            'type' => $atual->type->value,
            'description' => $atual->description,
            'amount' => $atual->amount === null ? null : (float) $atual->amount,
            'default_status' => $atual->default_status->value,
            'frequency' => $atual->frequency->value,
            'interval' => $atual->interval,
            'days_of_week' => $atual->days_of_week,
            'day_of_month' => $atual->day_of_month,
            'month_of_year' => $atual->month_of_year,
            'start_date' => $atual->start_date->toDateString(),
            'end_date' => $atual->end_date?->toDateString(),
        ] : ['interval' => 1];

        $mudancas = self::presentes([
            'category_id' => $campos['category_id'] ?? null,
            'type' => self::NATUREZAS[$campos['natureza'] ?? ''] ?? null,
            'description' => $atual ? ($campos['nova_descricao'] ?? null) : ($campos['descricao'] ?? null),
            'amount' => self::reais($campos['valor_centavos'] ?? null),
            'default_status' => isset($campos['pago']) ? ($campos['pago'] ? 'PAID' : 'PENDING') : null,
            'frequency' => self::FREQUENCIAS_RECORRENCIA[$campos['frequencia'] ?? ''] ?? null,
            'interval' => $campos['intervalo'] ?? null,
            'days_of_week' => $campos['dias_semana'] ?? null,
            'day_of_month' => $campos['dia_mes'] ?? null,
            'month_of_year' => $campos['mes'] ?? null,
            'start_date' => $atual ? ($campos['data_inicio'] ?? null) : ($campos['data'] ?? null),
            'end_date' => $campos['data_fim'] ?? null,
        ]);

        // Trocar de origem: conta e cartão se excluem.
        if (isset($campos['cartao_id'])) {
            $mudancas += ['card_id' => $campos['cartao_id'], 'account_id' => null];
        } elseif (isset($campos['conta_id'])) {
            $mudancas += ['account_id' => $campos['conta_id'], 'card_id' => null];
        }

        if (!empty($campos['sem_valor'])) {
            $mudancas['amount'] = null;
        }

        if (!empty($campos['sem_data_fim'])) {
            $mudancas['end_date'] = null;
        }

        $dominio = [...$base, ...$mudancas];
        $frequencia = $dominio['frequency'] ?? null;

        // O dia (e o mês) saem da data de início quando não são informados.
        if (in_array($frequencia, ['MONTHLY', 'YEARLY'], true)) {
            $dominio['day_of_month'] ??= (int) substr($dominio['start_date'], 8, 2);
        }

        if ($frequencia === 'YEARLY') {
            $dominio['month_of_year'] ??= (int) substr($dominio['start_date'], 5, 2);
        }

        if ($frequencia !== 'WEEKLY') {
            $dominio['days_of_week'] = null;
        }

        return $dominio;
    }

    /**
     * @param array<string, mixed> $campos no formato dos itens de lote
     * @return array<string, mixed> no formato do formulário de empréstimo
     */
    public static function emprestimo(array $campos): array
    {
        $livres = isset($campos['parcelas_livres']) ? array_map(fn (array $p) => self::presentes([
            'due_date' => $p['vencimento'] ?? null,
            'principal_amount' => self::reais($p['principal_centavos'] ?? null),
            'interest_amount' => self::reais($p['juros_centavos'] ?? null),
        ]), $campos['parcelas_livres']) : null;

        return self::presentes([
            'direction' => $campos['direcao'] ?? null,
            'counterparty' => $campos['contraparte'] ?? null,
            'description' => $campos['descricao'] ?? null,
            'principal' => self::reais($campos['valor_centavos'] ?? null),
            'contract_date' => $campos['data'] ?? null,
            'interest_type' => $campos['tipo_juros'] ?? null,
            'rate' => ($campos['tipo_juros'] ?? null) === 'SEM_JUROS' ? 0 : ($campos['taxa'] ?? null),
            'rate_period' => $campos['periodo_taxa'] ?? 'MES',
            'modality' => $campos['modalidade'] ?? null,
            'frequency' => $campos['frequencia'] ?? 'MENSAL',
            'due_day' => $campos['dia_vencimento'] ?? null,
            'due_day_adjustment' => $campos['ajuste_vencimento'] ?? null,
            'first_due_date' => $campos['primeiro_vencimento'] ?? ($livres ? min(array_column($livres, 'due_date') ?: [null]) : null),
            'installments' => $campos['parcelas'] ?? null,
            'grace_installments' => $campos['carencia'] ?? null,
            'custom_installments' => $livres,
            'account_id' => $campos['conta_id'] ?? null,
            'category_id' => $campos['category_id'] ?? null,
            'movimentar_conta' => $campos['movimentar_conta'] ?? null,
            'notes' => $campos['observacoes'] ?? null,
        ]);
    }

    public static function reais(?int $centavos): ?float
    {
        return $centavos === null ? null : $centavos / 100;
    }

    private static function presentes(array $dados): array
    {
        return array_filter($dados, fn ($valor) => $valor !== null);
    }
}
