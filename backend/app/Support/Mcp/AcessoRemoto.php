<?php

namespace App\Support\Mcp;

use App\Models\ConexaoAgente;
use App\Support\Agente\Habilidades;
use Laravel\Sanctum\Contracts\HasAbilities;

/** As habilidades de uma conexão remota, no formato que as rotas de agente já conferem. */
final class AcessoRemoto implements HasAbilities
{
    public function __construct(private readonly ConexaoAgente $conexao) {}

    public function can($ability)
    {
        return in_array($ability, Habilidades::paraNovoToken($this->conexao->pode_efetivar), true);
    }

    public function cant($ability)
    {
        return !$this->can($ability);
    }

    public function nome(): string
    {
        return "remoto: {$this->conexao->client_name}";
    }
}
