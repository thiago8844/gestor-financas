<?php

namespace App\Support\Agente;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Erro com código estável, para o agente saber o próximo passo. */
class ErroAgente extends RuntimeException
{
    public function __construct(
        public readonly string $codigo,
        string $mensagem,
        public readonly int $status = 422,
        public readonly array $dados = [],
    ) {
        parent::__construct($mensagem);
    }

    public function render(): JsonResponse
    {
        return response()->json(['codigo' => $this->codigo, 'message' => $this->getMessage(), ...$this->dados], $this->status);
    }

    /** Erros de regra do agente são respostas esperadas, não incidentes. */
    public function report(): bool
    {
        return true;
    }
}
