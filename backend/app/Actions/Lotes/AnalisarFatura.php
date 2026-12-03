<?php

namespace App\Actions\Lotes;

use App\Enums\TransactionStatus;
use App\Models\Fatura;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Support\Agente\Dinheiro;
use App\Support\Conciliacao\NormalizadorDescricao;
use App\Support\Duplicatas\MotivoRevisao;
use Illuminate\Support\Collection;

/**
 * Pareia as linhas da fatura do banco com o que já está no app. O pareamento é 1:1: cada
 * lançamento existente explica no máximo uma linha, e o que sobrar é "só no app".
 *
 * Quem decide é valor + data (ou número da parcela). A descrição só desempata, porque a do banco e
 * a que o usuário escreveu costumam ser bem diferentes.
 */
class AnalisarFatura
{
    private const DIAS = 4;

    /**
     * @param Collection<int, ItemLoteAgente> $itens
     * @return array{0: array<int, array>, 1: Collection<int, Transacao>} achados por id do item e o que só está no app
     */
    public static function executar(LoteAgente $lote, Collection $itens): array
    {
        $fatura = $lote->faturaNoApp();
        // Saldo rolado de pagamento parcial não é compra: quem o explica é o saldo anterior do banco.
        $livres = $fatura
            ? $fatura->parcelas()->whereNull('transfer_id')->orderBy('id')->get()->keyBy('id')
            : collect();
        $achados = [];

        $preenchidos = [];

        foreach ($itens->where('acao', ItemLoteAgente::PREENCHER_VALOR) as $item) {
            $alvo = $item->dados['lancamento_id'];
            $achados[$item->id] = isset($preenchidos[$alvo])
                ? self::achado(MotivoRevisao::REPETIDO_NO_LOTE, true, true)
                : self::achado(null, false, false);
            $preenchidos[$alvo] = true;
            $livres->forget($alvo);
        }

        $linhas = $itens->filter(fn (ItemLoteAgente $i) => in_array($i->acao, ItemLoteAgente::LANCAVEIS_FATURA, true));

        // 1) Já está na fatura: mesmo valor e mesma parcela, ou data próxima.
        self::parear($linhas, $livres, $achados, MotivoRevisao::JA_NA_FATURA, false, fn ($item, $t) => self::mesmoValor($item, $t)
            && (self::mesmaParcela($item, $t) && ($item->acao === ItemLoteAgente::PARCELA || self::dias($item, $t) <= self::DIAS)));

        // 2) Mesmo valor na fatura, mas data ou parcelamento não batem.
        self::parear($linhas, $livres, $achados, MotivoRevisao::POSSIVEL_DUPLICATA, true, fn ($item, $t) => self::mesmoValor($item, $t));

        // 3) Mesma parcela e data, valor diferente.
        self::parear($linhas, $livres, $achados, MotivoRevisao::VALOR_DIFERENTE, true, fn ($item, $t) => $item->acao === ItemLoteAgente::PARCELA
            && $t->amount !== null && self::mesmoTipo($item, $t) && self::mesmaParcela($item, $t) && self::dias($item, $t) <= self::DIAS);

        // 4) Recorrência esperando valor com nome parecido.
        self::parear($linhas, $livres, $achados, MotivoRevisao::LANCAMENTO_SEM_VALOR, true, fn ($item, $t) => $t->amount === null
            && self::mesmoTipo($item, $t) && NormalizadorDescricao::similaridade($item->descricao, $t->description) >= 0.5);

        $outras = self::emOutrasFaturas($lote, $fatura, $linhas);

        foreach ($linhas as $item) {
            if (isset($achados[$item->id])) {
                continue;
            }

            if ($achado = self::emOutraFatura($item, $outras)) {
                $achados[$item->id] = $achado;
            } elseif ($paga = self::parcelaEmFaturaPaga($lote, $item)) {
                $achados[$item->id] = self::achado(MotivoRevisao::FATURA_JA_PAGA, true, false, [[
                    'id' => null, 'data' => $paga->due_date->toDateString(), 'valor_centavos' => 0,
                    'descricao' => 'Fatura ' . $paga->reference_month->format('m/Y') . ' já tem pagamento',
                ]]);
            } elseif ($item->category_id === null && in_array($item->acao, [ItemLoteAgente::COMPRA, ItemLoteAgente::PARCELA], true)) {
                $achados[$item->id] = self::achado(MotivoRevisao::SEM_CATEGORIA, true, false);
            } else {
                $achados[$item->id] = self::achado(null, false, false);
            }
        }

        // Saldo anterior e pagamento servem só para conferir o total.
        foreach ($itens->whereIn('acao', ItemLoteAgente::SO_CONFERENCIA) as $item) {
            $achados[$item->id] = self::achado(null, false, true);
        }

        return [$achados, $livres->values()];
    }

    /** Pareia de forma gulosa os pares que satisfazem a regra, começando pelos mais parecidos. */
    private static function parear(
        Collection $linhas, Collection $livres, array &$achados, string $motivo, bool $revisar, callable $serve
    ): void {
        $pares = [];

        foreach ($linhas as $item) {
            if (isset($achados[$item->id])) {
                continue;
            }

            foreach ($livres as $t) {
                if ($serve($item, $t)) {
                    $pares[] = [$item, $t, self::dias($item, $t) - NormalizadorDescricao::similaridade($item->descricao, $t->description)];
                }
            }
        }

        usort($pares, fn ($a, $b) => [$a[2], $a[0]->id, $a[1]->id] <=> [$b[2], $b[0]->id, $b[1]->id]);

        foreach ($pares as [$item, $t]) {
            if (isset($achados[$item->id]) || !$livres->has($t->id)) {
                continue;
            }

            $achados[$item->id] = self::achado($motivo, $revisar, true, [self::candidato($t)]);
            $livres->forget($t->id);
        }
    }

    /** Compras do mesmo cartão fora desta fatura que podem ser a mesma coisa. */
    private static function emOutrasFaturas(LoteAgente $lote, ?Fatura $fatura, Collection $linhas): Collection
    {
        if ($linhas->isEmpty()) {
            return collect();
        }

        return Transacao::where('user_id', $lote->user_id)
            ->where('card_id', $lote->card_id)
            ->whereNull('transfer_id')
            ->whereNotNull('amount')
            ->when($fatura, fn ($q) => $q->where(fn ($q) => $q->whereNull('invoice_id')->orWhere('invoice_id', '!=', $fatura->id)))
            ->whereDate('accrual_date', '>=', $linhas->min('data')->copy()->subDays(self::DIAS)->toDateString())
            ->whereDate('accrual_date', '<=', $linhas->max('data')->copy()->addDays(self::DIAS)->toDateString())
            ->orderBy('id')
            ->get()
            ->keyBy('id');
    }

    private static function emOutraFatura(ItemLoteAgente $item, Collection $outras): ?array
    {
        $parcela = $item->acao === ItemLoteAgente::PARCELA;

        $achada = $outras->first(fn (Transacao $t) => self::mesmoValor($item, $t) && self::dias($item, $t) <= self::DIAS && ($parcela
            ? (int) $t->installment_total === $item->dados['parcelas_total'] && $t->installment_number >= $item->dados['parcela_atual']
            : (int) $t->installment_total <= 1));

        if (!$achada) {
            return null;
        }

        $outras->forget($achada->id);

        return self::achado($parcela ? MotivoRevisao::SERIE_EXISTENTE : MotivoRevisao::OUTRA_FATURA, true, true, [self::candidato($achada)]);
    }

    /** Uma das parcelas seguintes cairia em fatura que já tem pagamento. */
    private static function parcelaEmFaturaPaga(LoteAgente $lote, ItemLoteAgente $item): ?Fatura
    {
        if ($item->acao !== ItemLoteAgente::PARCELA || $item->dados['parcela_atual'] >= $item->dados['parcelas_total']) {
            return null;
        }

        $ate = $lote->mes_referencia->copy()->addMonthsNoOverflow($item->dados['parcelas_total'] - $item->dados['parcela_atual']);

        return Fatura::where('card_id', $lote->card_id)
            ->whereDate('reference_month', '>', $lote->mes_referencia->toDateString())
            ->whereDate('reference_month', '<=', $ate->toDateString())
            ->whereHas('parcelas', fn ($q) => $q->where('status', TransactionStatus::PAID))
            ->first();
    }

    private static function mesmoTipo(ItemLoteAgente $item, Transacao $t): bool
    {
        return $t->type === $item->tipoLancamento();
    }

    private static function mesmoValor(ItemLoteAgente $item, Transacao $t): bool
    {
        return $t->amount !== null && self::mesmoTipo($item, $t) && Dinheiro::centavos($t->amount) === $item->valor_centavos;
    }

    private static function mesmaParcela(ItemLoteAgente $item, Transacao $t): bool
    {
        if ($item->acao !== ItemLoteAgente::PARCELA) {
            return (int) $t->installment_total <= 1;
        }

        return (int) $t->installment_number === $item->dados['parcela_atual']
            && (int) $t->installment_total === $item->dados['parcelas_total'];
    }

    private static function dias(ItemLoteAgente $item, Transacao $t): int
    {
        return (int) abs($item->data->diffInDays($t->accrual_date));
    }

    private static function achado(?string $motivo, bool $revisar, bool $desmarcar, array $candidatos = []): array
    {
        return compact('motivo', 'revisar', 'desmarcar', 'candidatos');
    }

    private static function candidato(Transacao $t): array
    {
        $parcela = (int) $t->installment_total > 1 ? " ({$t->installment_number}/{$t->installment_total})" : '';

        return [
            'id' => $t->id,
            'data' => $t->accrual_date->toDateString(),
            'valor_centavos' => Dinheiro::centavos($t->amount),
            'descricao' => $t->description . $parcela,
        ];
    }
}
