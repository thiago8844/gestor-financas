<?php

namespace App\Actions\Lotes;

use App\Models\LoteAgente;

class DescartarLote
{
    /** Abandona um rascunho. Nada foi gravado, então nada precisa ser revertido. */
    public static function executar(LoteAgente $lote, int $versao): void
    {
        $lote->comBloqueio(function (LoteAgente $lote) use ($versao) {
            if ($lote->status === LoteAgente::DESCARTADO) {
                return;
            }

            $lote->exigirRascunho();
            $lote->exigirVersao($versao);
            $lote->update(['status' => LoteAgente::DESCARTADO, 'versao' => $lote->versao + 1]);
        });
    }
}
