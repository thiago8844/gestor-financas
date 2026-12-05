<?php

namespace App\Actions\Lotes;

use App\Enums\TransactionStatus;
use App\Models\EmprestimoEvento;
use App\Models\LoteAgente;
use App\Models\Notificacao;
use App\Models\Transacao;
use App\Support\Agente\ErroAgente;
use App\Support\Lotes\RetratoContrato;

class DesfazerContratos
{
    /**
     * Devolve recorrências e empréstimos ao que eram, do último item para o primeiro, tudo ou nada.
     * Chamar com o lote bloqueado, dentro de uma transação.
     */
    public static function executar(LoteAgente $lote): array
    {
        $removidos = 0;

        foreach ($lote->itens()->whereNotNull('resultado')->reorder()->orderByDesc('id')->get() as $item) {
            $feito = $item->resultado['contrato'];
            ['tipo' => $tipo, 'id' => $id, 'criados' => $criados] = $feito;
            $atual = RetratoContrato::capturar($tipo, $id);

            $motivo = match (true) {
                RetratoContrato::impressao($tipo, $atual, $criados) !== $feito['depois'] => 'houve mudança depois',
                Transacao::whereKey($criados)->whereNotNull('invoice_id')->get()->contains(
                    fn (Transacao $t) => Transacao::where('invoice_id', $t->invoice_id)->where('status', TransactionStatus::PAID)->exists()
                ) => 'a fatura já tem pagamento',
                default => null,
            };

            if ($motivo) {
                throw new ErroAgente('LANCAMENTO_ALTERADO', "Nada foi desfeito: {$item->descricao} ({$motivo}). Ajuste pelas telas do Gestor.", 409, [
                    'itens' => [['ref' => $item->ref, 'descricao' => $item->descricao, 'motivo' => $motivo]],
                ]);
            }

            if ($feito['evento_id']) {
                EmprestimoEvento::whereKey($feito['evento_id'])->delete();
            }

            RetratoContrato::restaurar($tipo, $id, $feito['antes'], $criados);

            if ($tipo === RetratoContrato::EMPRESTIMO && $feito['antes']['linha'] !== null) {
                EmprestimoEvento::create(['loan_id' => $id, 'type' => 'desfeito', 'message' => mb_substr("Desfeito pelo lote do agente: {$item->descricao}", 0, 255)]);
            }

            // O aviso "a recorrência lançou…" falaria de lançamentos que deixaram de existir.
            if ($tipo === RetratoContrato::RECORRENCIA && $criados) {
                Notificacao::where('user_id', $lote->user_id)->where('dedupe_key', 'like', "recorrencia_lancada:{$id}:%")
                    ->where('created_at', '>=', $lote->efetivado_at)->delete();
            }

            $removidos += count($criados);
        }

        return ['removidos' => $removidos];
    }
}
