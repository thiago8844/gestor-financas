<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Trilha do que cada token de agente fez. Sem conteúdo de documento nem o token em si. */
class OperacaoAgente extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'agent_operations';
    protected $guarded = ['id'];
    protected $casts = ['counts' => 'array'];
}
