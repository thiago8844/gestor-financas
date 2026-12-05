<?php

namespace App\Support\Lotes;

use App\Models\RecorrenciaTransacao;
use Carbon\Carbon;

/** Datas de uma recorrência que ainda nem foi salva: serve para perguntar e para mostrar. */
final class AgendaRecorrencia
{
    public const MAXIMO_ATRASADAS = 400;

    /** @return Carbon[] ocorrências desde $primeira que satisfazem $enquanto, respeitando o fim */
    public static function datas(RecorrenciaTransacao $recorrencia, Carbon $primeira, \Closure $enquanto, int $maximo): array
    {
        $datas = [];
        $data = $primeira->copy();

        while (count($datas) < $maximo && (!$recorrencia->end_date || $data->lte($recorrencia->end_date)) && $enquanto($data)) {
            $datas[] = $data;
            $data = $recorrencia->proximaOcorrenciaAPartirDe($data);
        }

        return $datas;
    }

    /** Ocorrências que já ficaram para trás (antes de hoje) numa recorrência que começa agora. */
    public static function atrasadas(array $dominio): array
    {
        $recorrencia = new RecorrenciaTransacao($dominio);

        return self::datas($recorrencia, $recorrencia->primeiraOcorrencia(), fn (Carbon $d) => $d->lt(now()->startOfDay()), self::MAXIMO_ATRASADAS + 1);
    }
}
