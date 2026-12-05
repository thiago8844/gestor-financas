<?php

namespace App\Actions\Lotes;

use App\Enums\DirecaoEmprestimo;
use App\Enums\StatusEmprestimo;
use App\Models\Emprestimo;
use App\Models\ItemLoteAgente as Acao;
use App\Models\LoteAgente;
use App\Models\RecorrenciaTransacao;
use App\Models\Transacao;
use App\Support\Agente\Dinheiro;
use App\Support\Duplicatas\MotivoRevisao;
use App\Support\Lotes\AgendaRecorrencia;
use App\Support\Lotes\ContratoDoAgente;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** Dúvidas de um lote de recorrências e empréstimos: o que pareceria registrado ou lançado duas vezes. */
class AnalisarContratos
{
    private const FOLGA_DIAS = 4;
    private const MAXIMO_CANDIDATOS = 10;

    /**
     * @param Collection<int, Acao> $itens
     * @return array<int, array{motivo: ?string, revisar: bool, desmarcar: bool, candidatos: array}>
     */
    public static function executar(LoteAgente $lote, Collection $itens): array
    {
        $achados = [];
        $vistos = [];

        foreach ($itens as $item) {
            $assinatura = json_encode([
                $item->acao, $item->account_id, $item->card_id, $item->valor_centavos, $item->data->toDateString(),
                mb_strtoupper($item->descricao),
                array_map(fn (string $campo) => $item->dados[$campo] ?? null, ['recorrencia_id', 'emprestimo_id', 'parcela', 'contraparte', 'frequencia']),
            ]);

            if (isset($vistos[$assinatura])) {
                $achados[$item->id] = self::duvida(MotivoRevisao::REPETIDO_NO_LOTE, true, [[
                    'id' => null, 'data' => $item->data->toDateString(), 'valor_centavos' => $item->valor_centavos,
                    'descricao' => "Item {$vistos[$assinatura]} deste lote",
                ]]);
                continue;
            }

            $vistos[$assinatura] = $item->ref;
            $achados[$item->id] = self::contra($lote->user_id, $item)
                ?? (($item->dados['leitura_incerta'] ?? false)
                    ? self::duvida(MotivoRevisao::LEITURA_INCERTA, false)
                    : ['motivo' => null, 'revisar' => false, 'desmarcar' => false, 'candidatos' => []]);
        }

        return $achados;
    }

    private static function contra(int $userId, Acao $item): ?array
    {
        return match ($item->acao) {
            Acao::CRIAR_RECORRENCIA => self::novaRecorrencia($userId, $item),
            Acao::LANCAR_RECORRENCIA => self::ocorrencias($userId, $item),
            Acao::CRIAR_EMPRESTIMO => self::novoEmprestimo($userId, $item),
            Acao::BAIXAR_PARCELA, Acao::AMORTIZAR, Acao::AUMENTAR => self::movimento($userId, $item),
            Acao::REVERTER_BAIXA, Acao::REFAZER_EMPRESTIMO => self::apaga($userId, $item),
            default => null,
        };
    }

    private static function novaRecorrencia(int $userId, Acao $item): ?array
    {
        $dominio = ContratoDoAgente::recorrencia(array_filter($item->paraEntrada(), fn ($v) => $v !== null));
        $centavos = $item->valor_centavos;

        $parecidas = RecorrenciaTransacao::where('user_id', $userId)
            ->where('active', true)
            ->where('type', $dominio['type'])
            ->where('frequency', $dominio['frequency'])
            ->get()
            ->filter(fn (RecorrenciaTransacao $r) => mb_strtoupper($r->description) === mb_strtoupper($item->descricao)
                || ($centavos && Dinheiro::centavos($r->amount) === $centavos
                    && ($item->card_id ? $r->card_id === $item->card_id : !$r->card_id && $r->account_id === $item->account_id)));

        if ($parecidas->isNotEmpty()) {
            return self::duvida(MotivoRevisao::POSSIVEL_DUPLICATA, true, $parecidas->take(self::MAXIMO_CANDIDATOS)->map(fn (RecorrenciaTransacao $r) => [
                'id' => null, 'data' => $r->next_run_date->toDateString(), 'valor_centavos' => Dinheiro::centavos($r->amount),
                'descricao' => "Recorrência {$r->id} já ativa: {$r->description}",
            ])->values()->all());
        }

        if (empty($item->dados['retroativo']) || !$centavos) {
            return null;
        }

        // As atrasadas vão virar lançamentos: algum deles já pode ter sido lançado à mão ou pelo extrato.
        $vinculados = $item->dados['lancamento_ids'] ?? [];
        $ate = $vinculados
            ? Transacao::whereKey($vinculados)->get()->max(fn (Transacao $t) => ($t->accrual_date ?? $t->date ?? $t->due_date)->toDateString())
            : null;
        $datas = array_filter(AgendaRecorrencia::atrasadas($dominio), fn (Carbon $d) => !$ate || $d->toDateString() > $ate);
        $candidatos = collect($datas)
            ->flatMap(fn (Carbon $d) => self::lancamentos($userId, $dominio['type'], $centavos, $d, $item->account_id, $item->card_id))
            ->reject(fn (array $c) => in_array($c['id'], $vinculados))
            ->unique('id')->take(self::MAXIMO_CANDIDATOS)->values()->all();

        return $candidatos ? self::duvida(MotivoRevisao::POSSIVEL_DUPLICATA, false, $candidatos) : null;
    }

    /** Ocorrência que talvez já tenha sido lançada à mão ou pelo extrato. */
    private static function ocorrencias(int $userId, Acao $item): ?array
    {
        $recorrencia = RecorrenciaTransacao::where('user_id', $userId)->find($item->dados['recorrencia_id'] ?? null);
        $centavos = $item->valor_centavos ?: Dinheiro::centavos($recorrencia?->amount);

        if (!$recorrencia?->active || !$centavos) {
            return null;
        }

        $datas = AgendaRecorrencia::datas(
            $recorrencia, $recorrencia->next_run_date, fn (Carbon $d) => $d->lte($item->data), self::MAXIMO_CANDIDATOS,
        );
        $candidatos = collect($datas)
            ->flatMap(fn (Carbon $d) => self::lancamentos(
                $userId, $recorrencia->type->value, $centavos, $d, $recorrencia->account_id, $recorrencia->card_id,
            ))
            ->unique('id')->take(self::MAXIMO_CANDIDATOS)->values()->all();

        return $candidatos ? self::duvida(MotivoRevisao::POSSIVEL_DUPLICATA, false, $candidatos) : null;
    }

    private static function novoEmprestimo(int $userId, Acao $item): ?array
    {
        $entrada = $item->dados;

        $parecidos = Emprestimo::where('user_id', $userId)
            ->where('status', '!=', StatusEmprestimo::CANCELADO)
            ->where('direction', $entrada['direcao'])
            ->get()
            ->filter(fn (Emprestimo $e) => mb_strtoupper($e->counterparty) === mb_strtoupper($entrada['contraparte'])
                && Dinheiro::centavos($e->principal) === $item->valor_centavos);

        if ($parecidos->isNotEmpty()) {
            return self::duvida(MotivoRevisao::POSSIVEL_DUPLICATA, true, $parecidos->take(self::MAXIMO_CANDIDATOS)->map(fn (Emprestimo $e) => [
                'id' => null, 'data' => $e->contract_date->toDateString(), 'valor_centavos' => Dinheiro::centavos($e->principal),
                'descricao' => "Empréstimo {$e->id} já registrado com {$e->counterparty}",
            ])->values()->all());
        }

        if (empty($entrada['movimentar_conta']) || !$item->account_id) {
            return null;
        }

        $tipo = DirecaoEmprestimo::from($entrada['direcao'])->tipoTransacaoContratacao()->value;
        $candidatos = self::lancamentos($userId, $tipo, $item->valor_centavos, $item->data, $item->account_id, null);

        return $candidatos ? self::duvida(MotivoRevisao::POSSIVEL_DUPLICATA, false, $candidatos) : null;
    }

    /** Pagamento, amortização ou aumento que talvez já esteja na conta (vindo do extrato, por exemplo). */
    private static function movimento(int $userId, Acao $item): ?array
    {
        $emprestimo = Emprestimo::where('user_id', $userId)->find($item->dados['emprestimo_id'] ?? null);
        $conta = $item->account_id ?? $emprestimo?->account_id;

        if (!$emprestimo || !$conta || ($item->acao === Acao::AUMENTAR && empty($item->dados['movimentar_conta']))) {
            return null;
        }

        $tipo = $item->acao === Acao::AUMENTAR ? $emprestimo->direction->tipoTransacaoContratacao() : $emprestimo->direction->tipoTransacao();
        $candidatos = self::lancamentos($userId, $tipo->value, $item->valor_centavos, $item->data, $conta, null);

        return $candidatos ? self::duvida(MotivoRevisao::POSSIVEL_DUPLICATA, false, $candidatos) : null;
    }

    private static function apaga(int $userId, Acao $item): ?array
    {
        $emprestimo = Emprestimo::where('user_id', $userId)->find($item->dados['emprestimo_id'] ?? null);

        if (!$emprestimo) {
            return null;
        }

        $lancamentos = $item->acao === Acao::REVERTER_BAIXA
            ? $emprestimo->parcelas()->where('number', $item->dados['parcela'])->first()?->transacoes()->get()
            : $emprestimo->transacoes()->whereNull('loan_installment_id')->get();

        return $lancamentos?->isNotEmpty()
            ? self::duvida(MotivoRevisao::ALTERA_LANCAMENTO, false, $lancamentos->map(self::candidato(...))->all())
            : null;
    }

    /** Lançamentos soltos (sem empréstimo nem recorrência) com o mesmo valor, perto da data. */
    private static function lancamentos(int $userId, string $tipo, int $centavos, Carbon $data, ?int $contaId, ?int $cartaoId): array
    {
        $coluna = $cartaoId ? 'DATE(COALESCE(accrual_date, date, due_date))' : 'DATE(COALESCE(date, due_date))';
        $valor = $centavos / 100;

        return Transacao::where('user_id', $userId)
            ->where('type', $tipo)
            ->whereNull('loan_id')
            ->whereNull('recurring_transaction_id')
            ->where(fn ($q) => $cartaoId ? $q->where('card_id', $cartaoId) : $q->where('account_id', $contaId)->whereNull('card_id'))
            ->whereBetween('amount', [$valor - 0.004, $valor + 0.004])
            ->whereRaw("$coluna BETWEEN ? AND ?", [
                $data->copy()->subDays(self::FOLGA_DIAS)->toDateString(), $data->copy()->addDays(self::FOLGA_DIAS)->toDateString(),
            ])
            ->orderBy('id')->limit(self::MAXIMO_CANDIDATOS)->get()
            ->map(self::candidato(...))->all();
    }

    private static function candidato(Transacao $t): array
    {
        return [
            'id' => $t->id, 'data' => ($t->date ?? $t->due_date ?? $t->accrual_date)->toDateString(),
            'valor_centavos' => Dinheiro::centavos($t->amount), 'descricao' => (string) $t->description,
        ];
    }

    private static function duvida(string $motivo, bool $desmarcar, array $candidatos = []): array
    {
        return ['motivo' => $motivo, 'revisar' => true, 'desmarcar' => $desmarcar, 'candidatos' => $candidatos];
    }
}
