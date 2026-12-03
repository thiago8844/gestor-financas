<?php

namespace App\Support\Lotes;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Roda uma operação de verdade e desfaz tudo no fim: o que ela devolve é exatamente o que aconteceria.
 * Só para operações cujo efeito fica todo no banco.
 */
final class Ensaio
{
    public static function executar(Closure $operacao): mixed
    {
        DB::beginTransaction();

        try {
            return $operacao();
        } finally {
            DB::rollBack();
        }
    }
}
