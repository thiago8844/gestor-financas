<?php

namespace App\Actions\Ofx\Exceptions;

use App\Models\OfxImport;
use RuntimeException;

class OfxVersaoDesatualizadaException extends RuntimeException
{
    public function __construct(public readonly OfxImport $importacao)
    {
        parent::__construct('O rascunho mudou desde a última leitura. Revise novamente antes de confirmar.');
    }
}
