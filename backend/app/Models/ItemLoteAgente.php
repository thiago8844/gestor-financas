<?php

namespace App\Models;

use App\Enums\TransactionType;
use App\Support\DividirParcelas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemLoteAgente extends Model
{
    public const DESPESA = 'DESPESA';
    public const RECEITA = 'RECEITA';
    public const TRANSFERENCIA = 'TRANSFERENCIA';
    public const DESPESA_CARTAO = 'DESPESA_CARTAO';

    public const ACOES = [self::DESPESA, self::RECEITA, self::TRANSFERENCIA, self::DESPESA_CARTAO];

    // Linhas de fatura.
    public const COMPRA = 'COMPRA';
    public const PARCELA = 'PARCELA';
    public const ESTORNO = 'ESTORNO';
    public const JUROS = 'JUROS';
    public const IOF = 'IOF';
    public const ENCARGO = 'ENCARGO';
    public const ANUIDADE = 'ANUIDADE';
    public const SALDO_ANTERIOR = 'SALDO_ANTERIOR';
    public const PAGAMENTO = 'PAGAMENTO';
    public const PREENCHER_VALOR = 'PREENCHER_VALOR';

    public const LANCAVEIS_FATURA = [
        self::COMPRA, self::PARCELA, self::ESTORNO, self::JUROS, self::IOF, self::ENCARGO, self::ANUIDADE,
    ];
    public const SO_CONFERENCIA = [self::SALDO_ANTERIOR, self::PAGAMENTO];
    public const ACOES_FATURA = [...self::LANCAVEIS_FATURA, ...self::SO_CONFERENCIA, self::PREENCHER_VALOR];

    // Propostas de resolução de uma conciliação.
    public const VINCULAR = 'VINCULAR';
    public const LANCAR = 'LANCAR';
    public const TRANSFERIR = 'TRANSFERIR';
    public const PAGAR_FATURA = 'PAGAR_FATURA';
    public const ADIAR = 'ADIAR';
    public const IGNORAR_LINHA = 'IGNORAR_LINHA';
    public const MANTER_SO_APP = 'MANTER_SO_APP';
    public const VOLTAR_PENDENTE = 'VOLTAR_PENDENTE';

    public const ACOES_DE_LINHA = [self::VINCULAR, self::LANCAR, self::TRANSFERIR, self::PAGAR_FATURA, self::ADIAR, self::IGNORAR_LINHA];
    public const ACOES_SO_NO_APP = [self::MANTER_SO_APP, self::VOLTAR_PENDENTE];
    public const ACOES_CONCILIACAO = [...self::ACOES_DE_LINHA, ...self::ACOES_SO_NO_APP];

    // Recorrências e empréstimos (lote de contratos). A coluna `acao` tem 20 caracteres.
    public const CRIAR_RECORRENCIA = 'CRIAR_RECORRENCIA';
    public const EDITAR_RECORRENCIA = 'EDITAR_RECORRENCIA';
    public const PAUSAR_RECORRENCIA = 'PAUSAR_RECORRENCIA';
    public const REATIVAR_RECORRENCIA = 'REATIVAR_RECORRENCIA';
    public const VINCULAR_RECORRENCIA = 'VINCULAR_RECORRENCIA';
    public const LANCAR_RECORRENCIA = 'LANCAR_RECORRENCIA';
    public const CRIAR_EMPRESTIMO = 'CRIAR_EMPRESTIMO';
    public const EDITAR_EMPRESTIMO = 'EDITAR_EMPRESTIMO';
    public const REFAZER_EMPRESTIMO = 'REFAZER_EMPRESTIMO';
    public const BAIXAR_PARCELA = 'BAIXAR_PARCELA';
    public const REVERTER_BAIXA = 'REVERTER_BAIXA';
    public const PARCELA_NAO_PAGA = 'PARCELA_NAO_PAGA';
    public const AMORTIZAR = 'AMORTIZAR';
    public const AUMENTAR = 'AUMENTAR';
    public const ENCERRAR_EMPRESTIMO = 'ENCERRAR_EMPRESTIMO';
    public const CANCELAR_EMPRESTIMO = 'CANCELAR_EMPRESTIMO';

    public const ACOES_RECORRENCIA = [
        self::CRIAR_RECORRENCIA, self::EDITAR_RECORRENCIA, self::PAUSAR_RECORRENCIA, self::REATIVAR_RECORRENCIA,
        self::VINCULAR_RECORRENCIA, self::LANCAR_RECORRENCIA,
    ];
    public const ACOES_EMPRESTIMO = [
        self::CRIAR_EMPRESTIMO, self::EDITAR_EMPRESTIMO, self::REFAZER_EMPRESTIMO, self::BAIXAR_PARCELA,
        self::REVERTER_BAIXA, self::PARCELA_NAO_PAGA, self::AMORTIZAR, self::AUMENTAR, self::ENCERRAR_EMPRESTIMO,
        self::CANCELAR_EMPRESTIMO,
    ];
    public const ACOES_CONTRATOS = [...self::ACOES_RECORRENCIA, ...self::ACOES_EMPRESTIMO];

    protected $table = 'agent_batch_items';
    protected $guarded = ['id'];

    protected $casts = [
        'valor_centavos' => 'integer',
        'data' => 'date',
        'dados' => 'array',
        'origem' => 'array',
        'selecionada' => 'boolean',
        'revisar' => 'boolean',
        'candidatos' => 'array',
        'resultado' => 'array',
        'editado_pelo_usuario_at' => 'datetime',
    ];

    public function lote(): BelongsTo
    {
        return $this->belongsTo(LoteAgente::class, 'batch_id');
    }

    public function conta(): BelongsTo
    {
        return $this->belongsTo(Conta::class, 'account_id');
    }

    public function contaDestino(): BelongsTo
    {
        return $this->belongsTo(Conta::class, 'to_account_id');
    }

    public function cartao(): BelongsTo
    {
        return $this->belongsTo(Cartao::class, 'card_id');
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class, 'category_id');
    }

    public function parcelas(): int
    {
        return (int) ($this->dados['parcelas'] ?? 1);
    }

    public function tipoLancamento(): TransactionType
    {
        return in_array($this->acao, [self::RECEITA, self::ESTORNO, self::PAGAMENTO], true) || ($this->dados['credito'] ?? false)
            ? TransactionType::INCOME
            : TransactionType::EXPENSE;
    }

    /** @return array<int, int> valor de cada parcela em centavos; a soma é sempre o valor do item */
    public function valoresParcelasCentavos(): array
    {
        if (!empty($this->dados['valores_parcelas_centavos'])) {
            return $this->dados['valores_parcelas_centavos'];
        }

        return array_map(
            fn (float $valor) => (int) round($valor * 100),
            DividirParcelas::dividir($this->valor_centavos / 100, $this->parcelas(), $this->dados['modo_centavos'] ?? DividirParcelas::MODO_ULTIMA)
        );
    }

    /** O item no mesmo formato em que é enviado: é sobre ele que as edições são aplicadas. */
    public function paraEntrada(): array
    {
        return [
            'acao' => $this->acao,
            'descricao' => $this->descricao,
            // Num contrato, zero é "sem valor": recorrência variável ou ação que não tem valor.
            'valor_centavos' => $this->valor_centavos === 0 && in_array($this->acao, self::ACOES_CONTRATOS, true)
                ? null : $this->valor_centavos,
            'data' => $this->data->toDateString(),
            'conta_id' => $this->account_id,
            'cartao_id' => $this->card_id,
            'conta_destino_id' => $this->to_account_id,
            'category_id' => $this->category_id,
            'budget_id' => $this->budget_id,
            'origem' => $this->origem,
            ...($this->dados ?? []),
        ];
    }
}
