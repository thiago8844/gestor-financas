<?php

namespace App\Actions\Ofx;

use App\Actions\Ofx\Exceptions\OfxImportacaoJaFinalizadaException;
use App\Actions\Ofx\Exceptions\OfxVersaoDesatualizadaException;
use App\Enums\OfxImportItemStatus;
use App\Enums\OfxImportStatus;
use App\Enums\TransactionStatus;
use App\Models\OfxImport;
use App\Models\OfxImportItem;
use App\Models\Transacao;
use Illuminate\Support\Facades\DB;

class ConfirmarImportacaoOfx
{
    /**
     * @param int[] $idsSelecionados ids de OfxImportItem PENDENTE que devem virar transações reais;
     *                                os demais PENDENTE viram IGNORADA.
     * @param ?int $versaoEsperada quando informada, recusa se o rascunho mudou desde a leitura
     */
    public static function executar(OfxImport $import, array $idsSelecionados, ?int $versaoEsperada = null): OfxImport
    {
        return DB::transaction(function () use ($import, $idsSelecionados, $versaoEsperada) {
            // O status é conferido com a linha bloqueada: duas confirmações simultâneas não gravam duas vezes.
            $import = OfxImport::whereKey($import->getKey())->lockForUpdate()->firstOrFail();

            if ($import->status !== OfxImportStatus::STAGED) {
                throw new OfxImportacaoJaFinalizadaException($import);
            }

            if ($versaoEsperada !== null && $import->versao !== $versaoEsperada) {
                throw new OfxVersaoDesatualizadaException($import);
            }

            $importadas = 0;
            $ignoradas = 0;
            $duplicadas = 0;
            $gravadas = [];
            $idsSelecionados = array_map('intval', $idsSelecionados);

            $itensPendentes = $import->itens()->where('status', OfxImportItemStatus::PENDENTE)->orderBy('id')->get();

            foreach ($itensPendentes as $item) {
                if (!in_array($item->id, $idsSelecionados, true)) {
                    $item->update([
                        'status' => OfxImportItemStatus::IGNORADA,
                        'selecionada' => false,
                    ]);

                    $ignoradas++;
                    continue;
                }

                $fitid = $item->fitid ?: null;
                $chave = "{$item->account_id}:{$fitid}";

                // (conta, FITID) é único. A colisão pode surgir depois do upload ou dentro do próprio arquivo.
                $correspondente = $fitid
                    ? Transacao::where('account_id', $item->account_id)->where('fitid', $fitid)->first()
                    : null;

                if ($correspondente) {
                    $anterior = $gravadas[$chave] ?? null;

                    if ($anterior && !self::mesmaLinha($anterior, $item)) {
                        // Banco que reaproveita o FITID em lançamentos diferentes: grava sem ele.
                        $fitid = null;
                    } else {
                        $item->update([
                            'status' => OfxImportItemStatus::DUPLICADA,
                            'selecionada' => false,
                            'matched_transaction_id' => $correspondente->id,
                        ]);

                        $duplicadas++;
                        continue;
                    }
                }

                $transacao = Transacao::create([
                    'user_id' => $item->user_id,
                    'account_id' => $item->account_id,
                    'category_id' => $item->category_id,
                    'budget_id' => $item->budget_id,
                    'type' => $item->type,
                    'description' => $item->descricao,
                    'amount' => $item->amount,
                    'status' => TransactionStatus::PAID,
                    'date' => $item->transaction_date,
                    'due_date' => $item->transaction_date,
                    'fitid' => $fitid,
                    'ofx_import_id' => $import->id,
                ]);

                $item->update([
                    'status' => OfxImportItemStatus::IMPORTADA,
                    'created_transaction_id' => $transacao->id,
                    'selecionada' => true,
                ]);

                if ($fitid) {
                    $gravadas[$chave] = $item;
                }

                $importadas++;
            }

            $import->update([
                'status' => OfxImportStatus::CONFIRMED,
                'imported_transactions' => $importadas,
                'ignored_transactions' => $ignoradas,
                'duplicate_transactions' => $import->duplicate_transactions + $duplicadas,
                'finalizada_at' => now(),
                'versao' => $import->versao + 1,
            ]);

            return $import->fresh(['itens', 'conta']);
        });
    }

    private static function mesmaLinha(OfxImportItem $a, OfxImportItem $b): bool
    {
        return $a->type === $b->type
            && (float) $a->amount === (float) $b->amount
            && $a->transaction_date->isSameDay($b->transaction_date)
            && $a->descricao_original === $b->descricao_original;
    }
}
