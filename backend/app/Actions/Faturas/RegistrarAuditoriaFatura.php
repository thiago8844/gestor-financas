<?php

namespace App\Actions\Faturas;

use App\Models\AuditoriaFatura;
use App\Models\Fatura;

class RegistrarAuditoriaFatura
{
    /** O total que o banco cobrou contra o total do app neste momento. Só compara e registra. */
    public static function executar(Fatura $fatura, float $totalBanco, ?string $nota = null): AuditoriaFatura
    {
        $totalApp = $fatura->resumoValores($fatura->parcelas()->get())['total'];

        return AuditoriaFatura::create([
            'user_id' => $fatura->user_id,
            'invoice_id' => $fatura->id,
            'bank_total' => round($totalBanco, 2),
            'app_total' => $totalApp,
            'difference' => round($totalBanco - $totalApp, 2),
            'note' => $nota,
        ]);
    }
}
