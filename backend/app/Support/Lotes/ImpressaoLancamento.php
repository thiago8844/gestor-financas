<?php

namespace App\Support\Lotes;

use App\Models\Transacao;

/** Retrato do lançamento no momento em que o lote o criou: desfazer só apaga o que continua igual. */
class ImpressaoLancamento
{
    private const CAMPOS = [
        'account_id', 'card_id', 'invoice_id', 'category_id', 'budget_id', 'type', 'status', 'amount', 'date',
        'due_date', 'accrual_date', 'description', 'transfer_id', 'recurring_transaction_id',
        'reconciliation_item_id', 'fitid',
    ];

    public static function de(Transacao $transacao): string
    {
        $atributos = $transacao->getAttributes();

        return hash('sha256', json_encode(array_map(fn (string $campo) => (string) ($atributos[$campo] ?? ''), self::CAMPOS)));
    }
}
