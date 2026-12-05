<?php

namespace App\Models;

use App\Support\Agente\ErroAgente;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class LoteAgente extends Model
{
    public const RASCUNHO = 'RASCUNHO';
    public const EFETIVADO = 'EFETIVADO';
    public const DESFEITO = 'DESFEITO';
    public const DESCARTADO = 'DESCARTADO';

    public const AVULSO = 'AVULSO';
    public const FATURA = 'FATURA';
    public const CONCILIACAO = 'CONCILIACAO';
    /** Recorrências e empréstimos. */
    public const CONTRATOS = 'CONTRATOS';

    public const MAXIMO_ITENS = 500;

    protected $table = 'agent_batches';
    protected $guarded = ['id'];

    protected $casts = [
        'versao' => 'integer',
        'mes_referencia' => 'date',
        'total_informado_centavos' => 'integer',
        'resultado' => 'array',
        'finalizar' => 'boolean',
        'efetivado_at' => 'datetime',
        'desfeito_at' => 'datetime',
    ];

    protected $attributes = ['versao' => 1, 'status' => self::RASCUNHO, 'tipo' => self::AVULSO, 'finalizar' => false];

    /**
     * Toda mudança no lote passa por aqui, com a linha bloqueada: tela e agente não gravam sobre
     * um estado que já mudou. Quem muda conteúdo é responsável por subir a versão.
     */
    public function comBloqueio(Closure $operacao): mixed
    {
        return DB::transaction(fn () => $operacao(static::whereKey($this->getKey())->lockForUpdate()->firstOrFail()));
    }

    public function exigirRascunho(): void
    {
        if ($this->status !== self::RASCUNHO) {
            throw new ErroAgente('LOTE_FINALIZADO', 'Este lote já foi efetivado, desfeito ou descartado.', 409, ['status' => $this->status]);
        }
    }

    public function exigirVersao(int $versao): void
    {
        if ($this->versao !== $versao) {
            throw new ErroAgente('VERSAO_ANTIGA', 'O lote mudou. Leia novamente antes de continuar.', 409, ['versao' => $this->versao]);
        }
    }

    public function ehFatura(): bool
    {
        return $this->tipo === self::FATURA;
    }

    public function ehConciliacao(): bool
    {
        return $this->tipo === self::CONCILIACAO;
    }

    public function ehContratos(): bool
    {
        return $this->tipo === self::CONTRATOS;
    }

    public function conciliacao(): BelongsTo
    {
        return $this->belongsTo(Conciliacao::class, 'reconciliation_id');
    }

    /** A fatura do cartão e mês do lote, se já existir no app. Não cria. */
    public function faturaNoApp(): ?Fatura
    {
        if (!$this->ehFatura() || !$this->card_id) {
            return null;
        }

        return Fatura::where('card_id', $this->card_id)
            ->whereDate('reference_month', $this->mes_referencia->toDateString())
            ->first();
    }

    public function cartao(): BelongsTo
    {
        return $this->belongsTo(Cartao::class, 'card_id');
    }

    public function itens(): HasMany
    {
        return $this->hasMany(ItemLoteAgente::class, 'batch_id')->orderBy('id');
    }

    public function documento(): BelongsTo
    {
        return $this->belongsTo(DocumentoAgente::class, 'document_id');
    }
}
