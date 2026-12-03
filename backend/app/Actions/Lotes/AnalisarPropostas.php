<?php

namespace App\Actions\Lotes;

use App\Actions\Conciliacao\Exceptions\ConciliacaoException;
use App\Actions\Conciliacao\RazaoDaConciliacao;
use App\Actions\Ofx\AnalisarImportacaoOfx;
use App\Enums\TransactionType;
use App\Models\Cartao;
use App\Models\Conciliacao;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Support\Agente\Dinheiro;
use App\Support\Conciliacao\Dto\LinhaExtrato;
use App\Support\Duplicatas\DetectorDeDuplicatas;
use App\Support\Duplicatas\MotivoRevisao;
use App\Support\Lotes\Ensaio;
use Illuminate\Support\Collection;

/** Quais propostas de conciliação o usuário precisa olhar antes de gravar. */
class AnalisarPropostas
{
    /** @return array<int, array{motivo: ?string, revisar: bool, desmarcar: bool, candidatos: array}> por id do item */
    public static function executar(LoteAgente $lote, Collection $itens): array
    {
        $conciliacao = $lote->conciliacao()->first();
        $achados = [];
        $vistos = [];
        $lancamentos = collect();

        foreach ($itens as $item) {
            if (!$conciliacao || $conciliacao->isFinalizada()) {
                $achados[$item->id] = self::aviso($item, MotivoRevisao::PROPOSTA_INVALIDA, 'A conciliação foi excluída ou finalizada.');
                continue;
            }

            $dados = $item->dados ?? [];
            $linha = isset($dados['linha_id']) ? $conciliacao->itens()->find($dados['linha_id']) : null;
            $usa = array_filter([isset($dados['linha_id']) ? "l{$dados['linha_id']}" : null, $dados['chave'] ?? null]);

            if ($repetido = collect($usa)->map(fn (string $u) => $vistos[$u] ?? null)->filter()->first()) {
                $achados[$item->id] = self::aviso($item, MotivoRevisao::REPETIDO_NO_LOTE, "A proposta {$repetido} usa a mesma linha ou lançamento.");
                continue;
            }

            if ($item->selecionada) {
                $vistos += array_fill_keys($usa, $item->ref);
            }

            if (isset($dados['linha_id']) && !$linha?->status->bloqueiaFechamento()) {
                $achados[$item->id] = self::aviso($item, MotivoRevisao::LINHA_JA_RESOLVIDA, 'A linha do extrato já foi resolvida ou não existe mais.');
            } elseif (in_array($item->acao, [ItemLoteAgente::LANCAR, ItemLoteAgente::TRANSFERIR], true)) {
                $lancamentos->push($item);
            } else {
                $achados[$item->id] = self::ensaiar($lote, $item);
            }
        }

        return $achados + ($lancamentos->isEmpty() ? [] : self::duplicatas($lote, $conciliacao, $lancamentos));
    }

    /** O que criaria lançamento novo não pode repetir o que já está no app. */
    private static function duplicatas(LoteAgente $lote, Conciliacao $conciliacao, Collection $itens): array
    {
        $tipo = fn (ItemLoteAgente $i) => TransactionType::from($i->dados['tipo']);
        $livres = RazaoDaConciliacao::livres($conciliacao);
        $pares = RazaoDaConciliacao::conciliador()->parear(
            $itens->map(fn (ItemLoteAgente $i) => new LinhaExtrato($i->id, $tipo($i), $i->valor_centavos / 100, $i->data->copy(), $i->descricao))->values()->all(),
            $livres->all()
        );
        $achados = [];

        foreach ($pares as $id => $par) {
            $entrada = $livres->firstWhere('chave', $par['chave']);
            $achados[$id] = [
                'motivo' => MotivoRevisao::POSSIVEL_DUPLICATA, 'revisar' => true, 'desmarcar' => true,
                'candidatos' => [[
                    'id' => $entrada->transacaoIds[0], 'data' => $entrada->data->toDateString(),
                    'valor_centavos' => Dinheiro::centavos(abs($entrada->valor)),
                    'descricao' => "{$entrada->descricao} (chave {$entrada->chave}: vincule em vez de lançar)",
                ]],
            ];
        }

        $restantes = $itens->reject(fn (ItemLoteAgente $i) => isset($achados[$i->id]));

        if ($restantes->isEmpty()) {
            return $achados;
        }

        $cartoes = Cartao::where('user_id', $lote->user_id)->get();
        $conciliados = Transacao::where('user_id', $lote->user_id)->whereNotNull('reconciliation_item_id')->pluck('id')->flip();
        $doApp = array_values(array_filter(
            AnalisarImportacaoOfx::lancamentos($lote->user_id, $restantes->min('data'), $restantes->max('data')),
            fn (array $l) => !$conciliados->has($l['id'])
        ));

        return $achados + (new DetectorDeDuplicatas())->analisar(
            $restantes->map(fn (ItemLoteAgente $i) => [
                'id' => $i->id, 'conta_id' => (int) $conciliacao->account_id, 'tipo' => $tipo($i), 'valor' => $i->valor_centavos / 100,
                'data' => $i->data->copy(), 'descricao' => $i->descricao, 'correspondente_id' => null,
                // Transferência não tem categoria.
                'categoria_id' => $i->acao === ItemLoteAgente::TRANSFERIR ? 0 : $i->category_id,
            ])->values()->all(),
            $doApp,
            AnalisarImportacaoOfx::faturas($cartoes),
            $cartoes->pluck('account_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
        );
    }

    /** Vínculos e decisões: ensaia a proposta para saber se passa e se mexe em algum valor. */
    private static function ensaiar(LoteAgente $lote, ItemLoteAgente $item): array
    {
        try {
            $resultado = Ensaio::executar(fn () => AplicarProposta::executar($lote, $item));
        } catch (ConciliacaoException $e) {
            return self::aviso($item, MotivoRevisao::PROPOSTA_INVALIDA, $e->getMessage());
        }

        $ajusta = $item->acao === ItemLoteAgente::VINCULAR && ($item->dados['ajustar_valor'] ?? false);

        return match (true) {
            $item->acao === ItemLoteAgente::VOLTAR_PENDENTE
                => self::aviso($item, MotivoRevisao::ALTERA_LANCAMENTO, 'O lançamento volta para pendente e sai do saldo.', false),
            $ajusta => self::aviso($item, MotivoRevisao::ALTERA_LANCAMENTO, 'O valor do lançamento no app passa a ser o do banco.', false),
            in_array($resultado['acao'], ['AJUSTADA', 'AJUSTADA_E_PAGA'], true)
                => self::aviso($item, MotivoRevisao::AJUSTE_NA_FATURA, $resultado['texto'], false),
            $resultado['acao'] === 'PAGA_PARCIAL' => self::aviso($item, MotivoRevisao::PAGAMENTO_PARCIAL, $resultado['texto'], false),
            default => ['motivo' => null, 'revisar' => false, 'desmarcar' => false, 'candidatos' => []],
        };
    }

    private static function aviso(ItemLoteAgente $item, string $motivo, string $texto, bool $desmarcar = true): array
    {
        return [
            'motivo' => $motivo, 'revisar' => true, 'desmarcar' => $desmarcar,
            'candidatos' => [['id' => null, 'data' => $item->data->toDateString(), 'valor_centavos' => 0, 'descricao' => $texto]],
        ];
    }
}
