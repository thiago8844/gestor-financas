<?php

namespace App\Actions\Ofx;

use App\Enums\OfxImportItemStatus;
use App\Models\Cartao;
use App\Models\Fatura;
use App\Models\OfxImport;
use App\Models\OfxImportItem;
use App\Models\Transacao;
use App\Support\Duplicatas\DetectorDeDuplicatas;
use Carbon\Carbon;

/**
 * Roda o detector sobre um rascunho aberto pelo agente e anota cada linha. Linhas que o usuário
 * já editou na tela ficam como ele deixou. Importações feitas pela tela não passam por aqui.
 */
class AnalisarImportacaoOfx
{
    private const FOLGA_DIAS = 30;

    public static function executar(OfxImport $import): OfxImport
    {
        $import->alterar(function (OfxImport $import) {
            $itens = $import->itens()
                ->whereIn('status', [OfxImportItemStatus::PENDENTE, OfxImportItemStatus::DUPLICADA])
                ->whereNull('editado_pelo_usuario_at')
                ->orderBy('id')
                ->get();

            $import->update(['analisada_at' => now()]);

            if ($itens->isEmpty()) {
                return;
            }

            $cartoes = Cartao::where('user_id', $import->user_id)->get();
            $analise = (new DetectorDeDuplicatas())->analisar(
                $itens->map(fn (OfxImportItem $item) => [
                    'id' => $item->id,
                    'conta_id' => (int) $item->account_id,
                    'tipo' => $item->type,
                    'valor' => (float) $item->amount,
                    'data' => Carbon::parse($item->transaction_date),
                    'descricao' => (string) $item->descricao_original,
                    'categoria_id' => $item->category_id,
                    'correspondente_id' => $item->status === OfxImportItemStatus::DUPLICADA ? $item->matched_transaction_id : null,
                ])->all(),
                self::lancamentos($import->user_id, $itens->min('transaction_date'), $itens->max('transaction_date')),
                self::faturas($cartoes),
                $cartoes->pluck('account_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            );

            foreach ($itens as $item) {
                $achado = $analise[$item->id];
                $pendente = $item->status === OfxImportItemStatus::PENDENTE;

                $item->update([
                    'revisar' => $pendente && $achado['revisar'],
                    'motivo_revisao' => $achado['motivo'],
                    'candidatos' => $achado['candidatos'] ?: null,
                    'selecionada' => $pendente && !$achado['desmarcar'],
                    'matched_transaction_id' => $item->matched_transaction_id ?? ($achado['candidatos'][0]['id'] ?? null),
                ]);
            }
        });

        return $import->fresh(['itens', 'conta']);
    }

    /** Lançamentos em conta ao redor do período, no formato do detector. Usado também pelos lotes. */
    public static function lancamentos(int $userId, $de, $ate): array
    {
        $inicio = Carbon::parse($de)->subDays(self::FOLGA_DIAS)->toDateString();
        $fim = Carbon::parse($ate)->addDays(self::FOLGA_DIAS)->toDateString();

        // Compra no cartão não é movimentação da conta: no extrato aparece só o pagamento da fatura.
        return Transacao::where('user_id', $userId)
            ->whereNull('card_id')
            ->where('is_initial_balance', false)
            ->whereNotNull('amount')
            ->whereRaw('DATE(COALESCE(date, due_date)) BETWEEN ? AND ?', [$inicio, $fim])
            ->orderBy('id')
            ->get()
            ->map(fn (Transacao $t) => [
                'id' => $t->id,
                'conta_id' => (int) $t->account_id,
                'tipo' => $t->type,
                'valor' => (float) $t->amount,
                'data' => ($t->isPaga() ? ($t->date ?? $t->due_date) : ($t->due_date ?? $t->date))->copy(),
                'descricao' => (string) $t->description,
                'pendente' => !$t->isPaga(),
                'fitid' => $t->fitid,
            ])
            ->all();
    }

    /** O total de cada fatura (no vencimento) e cada baixa já registrada. */
    public static function faturas($cartoes): array
    {
        $contas = $cartoes->pluck('account_id', 'id');
        $nomes = $cartoes->pluck('name', 'id');
        $lista = [];

        foreach (Fatura::with('parcelas')->whereIn('card_id', $contas->keys())->get() as $fatura) {
            $resumo = $fatura->resumoValores();
            $valores = [['data' => $fatura->due_date->toDateString(), 'valor' => $resumo['total']], ...$resumo['pagamentos']];

            foreach ($valores as $valor) {
                if ($valor['valor'] <= 0) {
                    continue;
                }

                $lista[] = [
                    'conta_id' => (int) $contas[$fatura->card_id],
                    'valor' => (float) $valor['valor'],
                    'data' => Carbon::parse($valor['data']),
                    'descricao' => 'Fatura ' . $nomes[$fatura->card_id] . ' ' . $fatura->reference_month->format('m/Y'),
                ];
            }
        }

        return $lista;
    }
}
