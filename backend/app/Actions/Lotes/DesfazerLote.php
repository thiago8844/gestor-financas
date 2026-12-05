<?php

namespace App\Actions\Lotes;

use App\Enums\TransactionStatus;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Models\Transferencia;
use App\Support\Agente\ErroAgente;
use App\Support\Lotes\ImpressaoLancamento;

class DesfazerLote
{
    /**
     * Apaga o que o lote criou, tudo ou nada. Recusa se algum lançamento mudou depois, ou se a
     * fatura dele já tem pagamento: isso se resolve pelas telas. Lançamento já excluído é ignorado.
     */
    public static function executar(LoteAgente $lote): array
    {
        return $lote->comBloqueio(function (LoteAgente $lote) {
            if ($lote->status === LoteAgente::DESFEITO) {
                return $lote->resultado;
            }

            if ($lote->status !== LoteAgente::EFETIVADO) {
                throw new ErroAgente('NADA_A_DESFAZER', 'Só um lote efetivado pode ser desfeito.', 409, ['status' => $lote->status]);
            }

            if ($lote->ehConciliacao()) {
                throw new ErroAgente('DESFAZER_PELA_TELA', 'Resoluções de conciliação são desfeitas linha a linha na tela da Conciliação.', 409, [
                    'conciliacao_id' => $lote->reconciliation_id,
                ]);
            }

            if ($lote->ehContratos()) {
                return self::concluir($lote, DesfazerContratos::executar($lote));
            }

            $apagar = collect();
            $esvaziar = collect();
            $impedidos = [];

            foreach ($lote->itens()->whereNotNull('resultado')->get() as $item) {
                $impressoes = $item->resultado['lancamentos'] ?? [];
                $lancamentos = Transacao::whereKey(array_keys($impressoes))->where('user_id', $lote->user_id)->lockForUpdate()->get();

                foreach ($lancamentos as $lancamento) {
                    $motivo = match (true) {
                        ImpressaoLancamento::de($lancamento) !== $impressoes[$lancamento->id] => 'o lançamento foi alterado depois',
                        $lancamento->invoice_id !== null && Transacao::where('invoice_id', $lancamento->invoice_id)
                            ->where('status', TransactionStatus::PAID)->exists() => 'a fatura já tem pagamento',
                        default => null,
                    };

                    if ($motivo) {
                        $impedidos[$item->ref] = ['ref' => $item->ref, 'descricao' => $item->descricao, 'motivo' => $motivo];
                    }
                }

                // Lançamento que já existia e só recebeu valor volta a ficar sem valor.
                if ($item->resultado['preenchido'] ?? false) {
                    $esvaziar = $esvaziar->concat($lancamentos);
                } else {
                    $apagar = $apagar->concat($lancamentos);
                }
            }

            if ($impedidos) {
                $lista = implode('; ', array_map(fn ($i) => "{$i['descricao']} ({$i['motivo']})", $impedidos));

                throw new ErroAgente('LANCAMENTO_ALTERADO', "Nada foi desfeito: {$lista}. Ajuste pelas telas do Gestor.", 409, [
                    'itens' => array_values($impedidos),
                ]);
            }

            // Os dois lados de uma transferência saem junto com ela (FK com cascade).
            Transferencia::whereKey($apagar->pluck('transfer_id')->filter()->unique())->delete();
            Transacao::whereKey($apagar->whereNull('transfer_id')->pluck('id'))->delete();

            Transacao::whereKey($esvaziar->pluck('id'))->update(['amount' => null]);

            return self::concluir($lote, ['removidos' => $apagar->count()]);
        });
    }

    private static function concluir(LoteAgente $lote, array $feito): array
    {
        $resultado = [...$lote->resultado, 'status' => LoteAgente::DESFEITO, ...$feito, 'desfeito_em' => now()->toIso8601String()];

        $lote->update([
            'status' => LoteAgente::DESFEITO,
            'versao' => $lote->versao + 1,
            'resultado' => $resultado,
            'desfeito_at' => now(),
        ]);

        return $resultado;
    }
}
