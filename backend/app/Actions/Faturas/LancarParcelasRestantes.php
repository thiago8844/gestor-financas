<?php

namespace App\Actions\Faturas;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Fatura;
use App\Models\Transacao;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LancarParcelasRestantes
{
    /**
     * A fatura mostra a parcela N/T de uma compra que não está no app: cria de N até T, a partir
     * DESTA fatura. As anteriores já passaram e não são inventadas.
     *
     * A parcela desta fatura entra como qualquer lançamento direto nela (paga, se a fatura já foi
     * paga); as seguintes nascem pendentes nas faturas dos meses seguintes.
     *
     * @param array{parcela_atual: int, parcelas_total: int, amount: float, description: string,
     *              accrual_date: string, category_id?: ?int, budget_id?: ?int} $dados
     * @return Collection<int, Transacao>
     */
    public static function executar(Fatura $fatura, array $dados): Collection
    {
        return DB::transaction(function () use ($fatura, $dados) {
            $grupo = (string) Str::uuid();
            $serie = fn (int $numero) => [
                'installment_number' => $numero,
                'installment_total' => $dados['parcelas_total'],
                'installment_group' => $grupo,
            ];

            $primeira = LancarNaFatura::executar($fatura, [...$dados, 'type' => TransactionType::EXPENSE->value]);
            $primeira->update($serie($dados['parcela_atual']));
            $criadas = collect([$primeira]);

            for ($numero = $dados['parcela_atual'] + 1; $numero <= $dados['parcelas_total']; $numero++) {
                $seguinte = ResolverFaturaCompra::localizarOuCriarPorReferencia(
                    $fatura->cartao,
                    $fatura->reference_month->copy()->addMonthsNoOverflow($numero - $dados['parcela_atual'])
                );

                $criadas->push(Transacao::create([
                    'user_id' => $fatura->user_id,
                    'account_id' => $primeira->account_id,
                    'card_id' => $fatura->card_id,
                    'invoice_id' => $seguinte->id,
                    'category_id' => $dados['category_id'] ?? null,
                    'budget_id' => $dados['budget_id'] ?? null,
                    'type' => TransactionType::EXPENSE,
                    'description' => $dados['description'],
                    'amount' => $dados['amount'],
                    'accrual_date' => $dados['accrual_date'],
                    'due_date' => $seguinte->due_date,
                    'date' => null,
                    'status' => TransactionStatus::PENDING,
                    ...$serie($numero),
                ]));
            }

            return $criadas;
        });
    }
}
