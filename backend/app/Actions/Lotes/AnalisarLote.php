<?php

namespace App\Actions\Lotes;

use App\Actions\Ofx\AnalisarImportacaoOfx;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Cartao;
use App\Models\Fatura;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Support\Duplicatas\DetectorDeDuplicatas;
use App\Support\Duplicatas\MotivoRevisao;
use App\Support\Lotes\PlanoDoItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Diz o que merece atenção em cada item de um lote. Olha o lote inteiro de uma vez, para que o
 * pareamento com o que já existe continue 1:1.
 */
class AnalisarLote
{
    private const FOLGA_DIAS = 30;

    /** Dúvidas que dependem do resto (app ou lote): podem surgir depois que o item foi analisado. */
    private const REABREM = [
        MotivoRevisao::POSSIVEL_DUPLICATA, MotivoRevisao::LANCAMENTO_PENDENTE, MotivoRevisao::PAGAMENTO_DE_FATURA,
        MotivoRevisao::TRANSFERENCIA_PROVAVEL, MotivoRevisao::FATURA_JA_PAGA, MotivoRevisao::REPETIDO_NO_LOTE,
        MotivoRevisao::JA_NA_FATURA, MotivoRevisao::VALOR_DIFERENTE, MotivoRevisao::OUTRA_FATURA,
        MotivoRevisao::SERIE_EXISTENTE, MotivoRevisao::LANCAMENTO_SEM_VALOR,
        MotivoRevisao::PROPOSTA_INVALIDA, MotivoRevisao::LINHA_JA_RESOLVIDA, MotivoRevisao::ALTERA_LANCAMENTO,
        MotivoRevisao::AJUSTE_NA_FATURA, MotivoRevisao::PAGAMENTO_PARCIAL,
    ];

    /** @return array<int, array{motivo: ?string, revisar: bool, desmarcar: bool, candidatos: array}> por id do item */
    public static function achados(LoteAgente $lote): array
    {
        $itens = $lote->itens()->with('cartao')->get();

        if ($itens->isEmpty()) {
            return [];
        }

        if ($lote->ehContratos()) {
            return AnalisarContratos::executar($lote, $itens);
        }

        // Duas linhas iguais do extrato são duas propostas: a repetição é vista pela linha usada.
        if ($lote->ehConciliacao()) {
            return AnalisarPropostas::executar($lote, $itens);
        }

        $achados = $lote->ehFatura() ? AnalisarFatura::executar($lote, $itens)[0] : self::contra($lote->user_id, $itens);
        $vistos = [];

        foreach ($itens as $item) {
            $achado = $achados[$item->id];
            $semDuvidaDoApp = !in_array($achado['motivo'], self::REABREM, true);
            // Linhas iguais em lugares diferentes do documento são duas compras; sem origem, é repetição.
            $assinatura = json_encode([
                $item->acao, $item->account_id, $item->card_id, $item->to_account_id,
                $item->valor_centavos, $item->data->toDateString(), mb_strtoupper($item->descricao),
                $item->origem['pagina'] ?? null, $item->origem['linha'] ?? null,
                $item->dados['parcela_atual'] ?? null, $item->dados['lancamento_id'] ?? null,
            ]);

            if (isset($vistos[$assinatura]) && !in_array($item->acao, ItemLoteAgente::SO_CONFERENCIA, true)) {
                $achado = self::duvida(MotivoRevisao::REPETIDO_NO_LOTE, true, [[
                    'id' => null, 'data' => $item->data->toDateString(), 'valor_centavos' => $item->valor_centavos,
                    'descricao' => "Item {$vistos[$assinatura]} deste lote",
                ]]);
            } elseif ($semDuvidaDoApp && ($paga = self::faturaPaga($item))) {
                $achado = self::duvida(MotivoRevisao::FATURA_JA_PAGA, false, [[
                    'id' => null, 'data' => $paga->due_date->toDateString(), 'valor_centavos' => 0,
                    'descricao' => 'Fatura ' . $paga->reference_month->format('m/Y') . ' já tem pagamento',
                ]]);
            } elseif ($semDuvidaDoApp && ($item->dados['leitura_incerta'] ?? false)) {
                $achado = self::duvida(MotivoRevisao::LEITURA_INCERTA, false);
            }

            $vistos[$assinatura] ??= $item->ref;
            $achados[$item->id] = $achado;
        }

        return $achados;
    }

    /**
     * Reabre a dúvida de itens selecionados quando apareceu algo que não existia quando foram
     * analisados (um extrato importado nesse meio tempo, por exemplo). Chamar com o lote bloqueado.
     *
     * @return bool se algum item mudou
     */
    public static function reabrirDuvidasNovas(LoteAgente $lote): bool
    {
        $achados = self::achados($lote);
        $mudou = false;

        foreach ($lote->itens()->where('selecionada', true)->get() as $item) {
            $achado = $achados[$item->id];

            if (!in_array($achado['motivo'], self::REABREM, true)) {
                continue;
            }

            if (!array_diff(self::chaves($achado['candidatos']), self::chaves($item->candidatos ?? []))) {
                continue;
            }

            $item->update([
                'revisar' => true,
                'motivo_revisao' => $achado['motivo'],
                'candidatos' => $achado['candidatos'],
                'selecionada' => !$achado['desmarcar'],
            ]);
            $mudou = true;
        }

        if ($mudou) {
            $lote->increment('versao');
        }

        return $mudou;
    }

    private static function chaves(array $candidatos): array
    {
        return array_map(fn (array $c) => $c['id'] ? "t{$c['id']}" : $c['descricao'] . '|' . $c['data'], $candidatos);
    }

    private static function duvida(string $motivo, bool $desmarcar, array $candidatos = []): array
    {
        return ['motivo' => $motivo, 'revisar' => true, 'desmarcar' => $desmarcar, 'candidatos' => $candidatos];
    }

    /** Compara os itens com o que já está no app. */
    private static function contra(int $userId, Collection $itens): array
    {
        $detector = new DetectorDeDuplicatas();
        $cartoes = Cartao::where('user_id', $userId)->get();
        $resultado = [];

        $linha = fn (int $id, ItemLoteAgente $item, int $contaId, TransactionType $tipo, int $centavos, Carbon $data, ?int $categoria) => [
            'id' => $id, 'conta_id' => $contaId, 'tipo' => $tipo, 'valor' => $centavos / 100, 'data' => $data,
            'descricao' => $item->descricao, 'categoria_id' => $categoria, 'correspondente_id' => null,
        ];

        $emConta = $itens->whereIn('acao', [ItemLoteAgente::DESPESA, ItemLoteAgente::RECEITA])->whereNotNull('account_id');
        $transferencias = $itens->where('acao', ItemLoteAgente::TRANSFERENCIA);
        $datas = $emConta->concat($transferencias)->flatMap(fn (ItemLoteAgente $i) => array_column(PlanoDoItem::movimentos($i), 'data'));

        if ($datas->isNotEmpty()) {
            $lancamentos = AnalisarImportacaoOfx::lancamentos($userId, $datas->min(), $datas->max());

            $resultado += $detector->analisar(
                $emConta->map(function (ItemLoteAgente $item) use ($linha) {
                    $primeiro = PlanoDoItem::movimentos($item)[0];

                    return $linha($item->id, $item, $primeiro['conta_id'], $item->tipoLancamento(), $primeiro['valor_centavos'], $primeiro['data'], $item->category_id);
                })->values()->all(),
                $lancamentos,
                AnalisarImportacaoOfx::faturas($cartoes),
                $cartoes->pluck('account_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            );

            // Transferência são dois lados (o de entrada vai com o id negativo); não precisa de categoria.
            $lados = $detector->analisar(
                $transferencias->flatMap(fn (ItemLoteAgente $item) => [
                    $linha($item->id, $item, (int) $item->account_id, TransactionType::EXPENSE, $item->valor_centavos, $item->data->copy(), 0),
                    $linha(-$item->id, $item, (int) $item->to_account_id, TransactionType::INCOME, $item->valor_centavos, $item->data->copy(), 0),
                ])->values()->all(),
                $lancamentos,
                [],
                [],
            );

            foreach ($transferencias as $item) {
                $resultado[$item->id] = $lados[$item->id]['revisar'] ? $lados[$item->id] : $lados[-$item->id];
            }
        }

        foreach ($itens->where('acao', ItemLoteAgente::DESPESA_CARTAO)->groupBy('card_id') as $cartaoId => $compras) {
            $resultado += $detector->analisar(
                $compras->map(fn (ItemLoteAgente $item) => $linha(
                    $item->id, $item, (int) $cartaoId, $item->tipoLancamento(),
                    $item->valoresParcelasCentavos()[0], $item->data->copy(), $item->category_id
                ))->values()->all(),
                self::comprasNoCartao($userId, (int) $cartaoId, $compras->min('data'), $compras->max('data')),
                [],
                [],
            );
        }

        // Item que perdeu a conta ou o cartão (excluídos) não tem com o que comparar.
        foreach ($itens as $item) {
            $resultado[$item->id] ??= ['motivo' => null, 'revisar' => false, 'desmarcar' => false, 'candidatos' => []];
        }

        return $resultado;
    }

    /** Compras já lançadas no cartão, comparadas pela data da compra e pela primeira parcela. */
    private static function comprasNoCartao(int $userId, int $cartaoId, Carbon $de, Carbon $ate): array
    {
        return Transacao::where('user_id', $userId)
            ->where('card_id', $cartaoId)
            ->whereNull('transfer_id')
            ->whereNotNull('amount')
            ->where(fn ($q) => $q->whereNull('installment_number')->orWhere('installment_number', 1))
            ->whereDate('accrual_date', '>=', $de->copy()->subDays(self::FOLGA_DIAS)->toDateString())
            ->whereDate('accrual_date', '<=', $ate->copy()->addDays(self::FOLGA_DIAS)->toDateString())
            ->orderBy('id')
            ->get()
            ->map(fn (Transacao $t) => [
                'id' => $t->id, 'conta_id' => $cartaoId, 'tipo' => $t->type, 'valor' => (float) $t->amount,
                'data' => $t->accrual_date->copy(), 'descricao' => (string) $t->description,
                'pendente' => false, 'fitid' => null,
            ])
            ->all();
    }

    /** A primeira fatura já paga (total ou em parte) em que a compra cairia. */
    private static function faturaPaga(ItemLoteAgente $item): ?Fatura
    {
        foreach (PlanoDoItem::faturas($item) as $parcela) {
            $fatura = Fatura::where('card_id', $item->card_id)
                ->whereDate('reference_month', $parcela['mes']->toDateString())
                ->whereHas('parcelas', fn ($q) => $q->where('status', TransactionStatus::PAID))
                ->first();

            if ($fatura) {
                return $fatura;
            }
        }

        return null;
    }
}
