<?php

namespace App\Support\Duplicatas;

/** Por que uma linha do rascunho merece atenção. */
final class MotivoRevisao
{
    public const JA_CADASTRADA = 'JA_CADASTRADA';
    public const POSSIVEL_DUPLICATA = 'POSSIVEL_DUPLICATA';
    public const LANCAMENTO_PENDENTE = 'LANCAMENTO_PENDENTE';
    public const PAGAMENTO_DE_FATURA = 'PAGAMENTO_DE_FATURA';
    public const TRANSFERENCIA_PROVAVEL = 'TRANSFERENCIA_PROVAVEL';
    public const SEM_CATEGORIA = 'SEM_CATEGORIA';

    // Só nos lotes de lançamentos.
    public const REPETIDO_NO_LOTE = 'REPETIDO_NO_LOTE';
    public const FATURA_JA_PAGA = 'FATURA_JA_PAGA';
    public const LEITURA_INCERTA = 'LEITURA_INCERTA';

    // Só nos lotes de fatura.
    public const JA_NA_FATURA = 'JA_NA_FATURA';
    public const VALOR_DIFERENTE = 'VALOR_DIFERENTE';
    public const OUTRA_FATURA = 'OUTRA_FATURA';
    public const SERIE_EXISTENTE = 'SERIE_EXISTENTE';
    public const LANCAMENTO_SEM_VALOR = 'LANCAMENTO_SEM_VALOR';

    // Só nos lotes de conciliação.
    public const PROPOSTA_INVALIDA = 'PROPOSTA_INVALIDA';
    public const LINHA_JA_RESOLVIDA = 'LINHA_JA_RESOLVIDA';
    public const ALTERA_LANCAMENTO = 'ALTERA_LANCAMENTO';
    public const AJUSTE_NA_FATURA = 'AJUSTE_NA_FATURA';
    public const PAGAMENTO_PARCIAL = 'PAGAMENTO_PARCIAL';
}
