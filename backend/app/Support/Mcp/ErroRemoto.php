<?php

namespace App\Support\Mcp;

use RuntimeException;

/** Erro com código estável, para o agente saber o próximo passo. */
final class ErroRemoto extends RuntimeException
{
    public function __construct(public readonly string $codigo, string $mensagem, public readonly array $dados = [])
    {
        parent::__construct($mensagem);
    }

    public function paraAgente(): array
    {
        return ['codigo' => $this->codigo, 'mensagem' => $this->getMessage(), ...$this->dados];
    }
}
