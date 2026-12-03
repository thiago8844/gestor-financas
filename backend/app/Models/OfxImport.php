<?php

namespace App\Models;

use App\Enums\OfxImportStatus;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class OfxImport extends Model
{
    protected $table = 'ofx_imports';
    protected $guarded = ['id'];

    protected $casts = [
        'status' => OfxImportStatus::class,
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'finalizada_at' => 'datetime',
        'undone_at' => 'datetime',
        'analisada_at' => 'datetime',
        'versao' => 'integer',
    ];

    protected $attributes = ['versao' => 1];

    /**
     * Toda mudança no rascunho passa por aqui: bloqueia a linha e sobe a versão, para que tela e
     * agente não confirmem sobre um estado que já mudou.
     */
    public function alterar(Closure $mudanca): mixed
    {
        return DB::transaction(function () use ($mudanca) {
            $travada = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $resultado = $mudanca($travada);
            static::whereKey($this->getKey())->increment('versao');

            return $resultado;
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conta(): BelongsTo
    {
        return $this->belongsTo(Conta::class, 'account_id');
    }

    public function itens(): HasMany
    {
        return $this->hasMany(OfxImportItem::class, 'ofx_import_id');
    }

    public function transacoes(): HasMany
    {
        return $this->hasMany(Transacao::class, 'ofx_import_id');
    }

    public function podeDesfazer(): bool
    {
        return $this->status === OfxImportStatus::CONFIRMED;
    }

    public function podeReabrir(): bool
    {
        return $this->status === OfxImportStatus::UNDONE;
    }
}
