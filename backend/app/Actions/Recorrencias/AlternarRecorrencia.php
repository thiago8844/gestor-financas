<?php

namespace App\Actions\Recorrencias;

use App\Models\RecorrenciaTransacao;

class AlternarRecorrencia
{
    public static function executar(RecorrenciaTransacao $recorrencia, bool $ativa): void
    {
        $recorrencia->active = $ativa;

        // Ao reativar, recalcula a próxima geração a partir de hoje pra não gerar tudo que ficou pra trás.
        if ($ativa) {
            self::agendarDeHojeEmDiante($recorrencia);
        }

        $recorrencia->save();
    }

    /** A próxima geração passa a ser a primeira ocorrência de hoje (ou do início) em diante. */
    public static function agendarDeHojeEmDiante(RecorrenciaTransacao $recorrencia): void
    {
        $hoje = now()->startOfDay();
        $inicio = $recorrencia->start_date->greaterThan($hoje) ? $recorrencia->start_date : $hoje;
        $proxima = $recorrencia->proximaOcorrenciaAPartirDe($inicio->copy()->subDay());

        $recorrencia->next_run_date = $proxima->toDateString();
    }
}
