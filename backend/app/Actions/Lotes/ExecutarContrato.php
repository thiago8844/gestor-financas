<?php

namespace App\Actions\Lotes;

use App\Actions\AtualizarRecorrenciaTransacao;
use App\Actions\CriarRecorrenciaTransacao;
use App\Actions\Emprestimos\AjustarEmprestimo;
use App\Actions\Emprestimos\BaixarParcela;
use App\Actions\Emprestimos\CancelarEmprestimo;
use App\Actions\Emprestimos\CriarEmprestimo;
use App\Actions\Emprestimos\EncerrarEmprestimo;
use App\Actions\Emprestimos\RefazerContratoEmprestimo;
use App\Actions\Emprestimos\ReverterBaixa;
use App\Actions\GerarTransacoesRecorrentes;
use App\Actions\Recorrencias\AlternarRecorrencia;
use App\Actions\Recorrencias\VincularLancamentosRecorrencia;
use App\Enums\TransactionStatus;
use App\Models\Emprestimo;
use App\Models\EmprestimoAjuste;
use App\Models\EmprestimoEvento;
use App\Models\EmprestimoParcela;
use App\Models\ItemLoteAgente as Acao;
use App\Models\LoteAgente;
use App\Models\RecorrenciaTransacao;
use App\Models\Transacao;
use App\Support\Lotes\AgendaRecorrencia;
use App\Support\Lotes\ContratoDoAgente;
use App\Support\Lotes\DescreverContrato;
use App\Support\Lotes\RegrasItemLote;
use App\Support\Lotes\RetratoContrato;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Aplica um item de recorrência ou empréstimo pelas mesmas ações das telas e guarda o retrato de
 * antes. A prévia chama isto dentro de um ensaio; a efetivação, de verdade.
 */
class ExecutarContrato
{
    private const MAXIMO_POR_LANCAMENTO = 60;

    /**
     * @return array{tipo: string, id: int, antes: array, depois: string, criados: int[], apagados: int, evento_id: ?int, texto: string}
     * @throws DomainException|\InvalidArgumentException|\App\Support\Agente\ErroAgente
     */
    public static function executar(LoteAgente $lote, Acao $item): array
    {
        // Conta, categoria ou o próprio contrato podem ter mudado desde o rascunho.
        RegrasItemLote::colunas($lote, $item->ref, $item->paraEntrada());

        return DB::transaction(function () use ($lote, $item) {
            $entrada = array_filter($item->paraEntrada(), fn ($valor) => $valor !== null);
            $tipo = in_array($item->acao, Acao::ACOES_RECORRENCIA, true) ? RetratoContrato::RECORRENCIA : RetratoContrato::EMPRESTIMO;
            $id = $entrada[$tipo . '_id'] ?? null;
            $antes = RetratoContrato::capturar($tipo, $id);

            [$id, $texto, $evento] = $tipo === RetratoContrato::RECORRENCIA
                ? [...self::recorrencia($lote->user_id, $item->acao, $entrada), null]
                : self::emprestimo($lote->user_id, $item->acao, $entrada);

            // Lançamento só vinculado passa a fazer parte da recorrência, mas não foi criado aqui.
            $novos = array_values(array_diff(
                RetratoContrato::criados($antes, RetratoContrato::capturar($tipo, $id)),
                $entrada['lancamento_ids'] ?? [],
            ));
            Transacao::whereKey($novos)->update(['agent_batch_item_id' => $item->id]);
            $depois = RetratoContrato::capturar($tipo, $id);

            return [
                'tipo' => $tipo,
                'id' => $id,
                'antes' => $antes,
                'depois' => RetratoContrato::impressao($tipo, $depois, $novos),
                'criados' => $novos,
                'apagados' => count(array_diff(array_column($antes['lancamentos'], 'id'), array_column($depois['lancamentos'], 'id'))),
                'evento_id' => $evento,
                'texto' => $texto,
            ];
        });
    }

    /** @return array{0: int, 1: string} */
    private static function recorrencia(int $userId, string $acao, array $entrada): array
    {
        if ($acao === Acao::CRIAR_RECORRENCIA) {
            return self::criarRecorrencia($userId, $entrada);
        }

        $recorrencia = RecorrenciaTransacao::where('user_id', $userId)->lockForUpdate()->findOrFail($entrada['recorrencia_id']);

        if ($acao === Acao::VINCULAR_RECORRENCIA) {
            $quantos = VincularLancamentosRecorrencia::vincular($recorrencia, $entrada['lancamento_ids']);

            return [$recorrencia->id, "{$quantos} lançamento(s) vinculado(s). " . self::proxima($recorrencia->fresh())];
        }

        if ($acao === Acao::LANCAR_RECORRENCIA) {
            return [$recorrencia->id, self::lancarRecorrencia($recorrencia, $entrada)];
        }

        if ($acao === Acao::EDITAR_RECORRENCIA) {
            $pausada = !$recorrencia->active;
            AtualizarRecorrenciaTransacao::executar($recorrencia, $userId, ContratoDoAgente::recorrencia($entrada, $recorrencia));
            $reativou = $pausada && $recorrencia->active ? ' A mudança de agenda reativa a recorrência.' : '';

            return [$recorrencia->id, 'Recorrência alterada.' . $reativou . ' ' . self::proxima($recorrencia)];
        }

        $ativar = $acao === Acao::REATIVAR_RECORRENCIA;

        if ($recorrencia->active === $ativar) {
            throw new DomainException($ativar ? 'Esta recorrência já está ativa.' : 'Esta recorrência já está pausada.');
        }

        AlternarRecorrencia::executar($recorrencia, $ativar);

        if ($ativar && $recorrencia->end_date && $recorrencia->next_run_date->gt($recorrencia->end_date)) {
            throw new DomainException("Esta recorrência terminou em {$recorrencia->end_date->format('d/m/Y')}. Mude a data final antes de reativar.");
        }

        return [$recorrencia->id, $ativar ? 'Recorrência reativada. ' . self::proxima($recorrencia) : 'Recorrência pausada: nada mais é lançado.'];
    }

    /**
     * Lança agora as ocorrências que faltam até a data do item: as vencidas ou, com data futura, as
     * próximas adiantadas. Valor e situação informados valem só para o que está sendo lançado.
     */
    private static function lancarRecorrencia(RecorrenciaTransacao $recorrencia, array $entrada): string
    {
        if (!$recorrencia->active) {
            throw new DomainException('Esta recorrência está pausada ou encerrada. Reative antes de lançar.');
        }

        $ate = Carbon::parse($entrada['data'])->startOfDay();
        $datas = AgendaRecorrencia::datas(
            $recorrencia, $recorrencia->next_run_date, fn (Carbon $d) => $d->lte($ate), self::MAXIMO_POR_LANCAMENTO + 1,
        );

        if (!$datas) {
            throw new DomainException(
                "Não há ocorrência a lançar até {$ate->format('d/m/Y')}: a próxima é em {$recorrencia->next_run_date->format('d/m/Y')}. "
                . 'Para adiantar, informe essa data.'
            );
        }

        if (count($datas) > self::MAXIMO_POR_LANCAMENTO) {
            throw new DomainException('São mais de ' . self::MAXIMO_POR_LANCAMENTO . ' ocorrências de uma vez. Lance em partes, com uma data mais próxima.');
        }

        $valor = ContratoDoAgente::reais($entrada['valor_centavos'] ?? null);
        $pago = $entrada['pago'] ?? null;

        if (($valor !== null || $pago !== null) && count($datas) > 1) {
            throw new DomainException('Valor ou situação valem para uma ocorrência por vez: use a data da primeira, ' . $datas[0]->format('d/m/Y') . '.');
        }

        $nascePaga = !$recorrencia->card_id && $recorrencia->default_status === TransactionStatus::PAID;

        // Adiantar não é pagar: se ela nasce paga, o usuário diz se o dinheiro já saiu.
        if ($pago === null && $nascePaga && end($datas)->gt(now())) {
            throw new DomainException('Ocorrência futura de recorrência que nasce paga: informe pago true ou false.');
        }

        if ($pago && $valor === null && $recorrencia->amount === null) {
            throw new DomainException('Informe o valor para lançar como pago.');
        }

        $antes = $recorrencia->transacoes()->pluck('id');
        $quantas = (new GerarTransacoesRecorrentes())->gerarDaRecorrencia($recorrencia, $ate, avisar: false);

        if ($valor !== null || $pago !== null) {
            $lancamento = $recorrencia->transacoes()->whereNotIn('id', $antes)->sole();
            $vencimento = $datas[0];

            $lancamento->update([
                ...($valor !== null ? ['amount' => $valor] : []),
                ...match ($pago) {
                    true => [
                        'status' => TransactionStatus::PAID, 'due_date' => $vencimento,
                        'date' => $vencimento->gt(now()) ? now()->startOfDay() : $vencimento,
                    ],
                    false => ['status' => TransactionStatus::PENDING, 'date' => null, 'due_date' => $vencimento],
                    null => [],
                },
            ]);
        }

        $quais = implode(', ', array_map(fn (Carbon $d) => $d->format('d/m/Y'), $datas));
        $semValor = $valor === null && $recorrencia->amount === null ? ' Sem valor: preencha depois.' : '';

        return "{$quantas} ocorrência(s) lançada(s): {$quais}.{$semValor} " . self::proxima($recorrencia->refresh());
    }

    private static function criarRecorrencia(int $userId, array $entrada): array
    {
        $recorrencia = CriarRecorrenciaTransacao::executar($userId, ContratoDoAgente::recorrencia($entrada));
        $textos = ['Recorrência criada.'];

        if (!empty($entrada['lancamento_ids'])) {
            $quantos = VincularLancamentosRecorrencia::vincular($recorrencia, $entrada['lancamento_ids']);
            $textos[] = "{$quantos} lançamento(s) já existente(s) vinculado(s).";
            $recorrencia->refresh();
        }

        if (!empty($entrada['retroativo'])) {
            $gerados = (new GerarTransacoesRecorrentes())->gerarDaRecorrencia($recorrencia);
            $textos[] = "{$gerados} ocorrência(s) vencida(s) lançada(s) agora.";
            $recorrencia->refresh();
        } elseif ($recorrencia->active && $recorrencia->next_run_date->lt(now()->startOfDay())) {
            AlternarRecorrencia::agendarDeHojeEmDiante($recorrencia);
            $recorrencia->active = !$recorrencia->end_date || $recorrencia->next_run_date->lte($recorrencia->end_date);
            $recorrencia->save();
            $textos[] = 'As ocorrências anteriores a hoje não serão lançadas.';
        }

        $textos[] = self::proxima($recorrencia);

        return [$recorrencia->id, implode(' ', $textos)];
    }

    private static function proxima(RecorrenciaTransacao $recorrencia): string
    {
        return $recorrencia->active
            ? "Próxima geração: {$recorrencia->next_run_date->format('d/m/Y')}."
            : 'Sem próximas gerações.';
    }

    /** @return array{0: int, 1: string, 2: ?int} */
    private static function emprestimo(int $userId, string $acao, array $entrada): array
    {
        if ($acao === Acao::CRIAR_EMPRESTIMO) {
            return [...self::criarEmprestimo($userId, $entrada), null];
        }

        $emprestimo = Emprestimo::where('user_id', $userId)->lockForUpdate()->findOrFail($entrada['emprestimo_id']);
        $parcela = isset($entrada['parcela']) ? self::parcela($emprestimo, (int) $entrada['parcela']) : null;
        $valor = ContratoDoAgente::reais($entrada['valor_centavos'] ?? null);
        $evento = null;

        switch ($acao) {
            case Acao::EDITAR_EMPRESTIMO:
                $emprestimo->update(array_filter([
                    'counterparty' => $entrada['contraparte'] ?? null,
                    'description' => $entrada['nova_descricao'] ?? null,
                    'notes' => $entrada['observacoes'] ?? null,
                    'account_id' => $entrada['conta_id'] ?? null,
                    'category_id' => $entrada['category_id'] ?? null,
                ], fn ($v) => $v !== null));
                $texto = 'Dados do empréstimo alterados.';
                break;

            case Acao::REFAZER_EMPRESTIMO:
                RefazerContratoEmprestimo::executar($emprestimo, ContratoDoAgente::emprestimo($entrada));
                $texto = 'Condições refeitas: cronograma novo.';
                break;

            case Acao::BAIXAR_PARCELA:
                $paga = BaixarParcela::executar($emprestimo, $parcela, [
                    'amount' => $valor, 'paid_at' => $entrada['data'], 'account_id' => $entrada['conta_id'] ?? null,
                ]);
                $texto = $paga->emAberto()
                    ? "Pagamento parcial da parcela {$paga->number}: ainda faltam " . DescreverContrato::reais($paga->restante()) . '.'
                    : "Parcela {$paga->number} quitada.";
                break;

            case Acao::REVERTER_BAIXA:
                ReverterBaixa::executar($emprestimo, $parcela);
                $texto = "Pagamentos da parcela {$parcela->number} revertidos: os lançamentos deles são apagados.";
                break;

            case Acao::PARCELA_NAO_PAGA:
                if (!$parcela->emAberto()) {
                    throw new DomainException('Esta parcela não está em aberto.');
                }

                $evento = EmprestimoEvento::registrar(
                    $emprestimo,
                    'parcela_nao_paga',
                    mb_substr("Parcela {$parcela->number} registrada como não paga" . (isset($entrada['nota']) ? ": {$entrada['nota']}" : ''), 0, 255),
                    $parcela->id,
                )->id;
                $texto = "Ocorrência registrada no histórico: parcela {$parcela->number} não paga.";
                break;

            case Acao::AMORTIZAR:
            case Acao::AUMENTAR:
                $depois = AjustarEmprestimo::executar($emprestimo->load('ajustes'), [
                    'type' => $acao === Acao::AMORTIZAR ? EmprestimoAjuste::AMORTIZACAO : EmprestimoAjuste::AUMENTO,
                    'amount' => $valor,
                    'date' => $entrada['data'],
                    'mode' => $entrada['modo'] ?? null,
                    'installments' => $entrada['parcelas'] ?? null,
                    'account_id' => $entrada['conta_id'] ?? null,
                    'movimentar_conta' => $entrada['movimentar_conta'] ?? null,
                ]);
                $ajuste = $depois->ajustes()->reorder()->latest('id')->first();
                $texto = 'Saldo devedor ' . DescreverContrato::reais($ajuste->balance_before) . ' → ' . DescreverContrato::reais($ajuste->balance_after)
                    . ((float) $ajuste->accrued_interest > 0 ? ', mais ' . DescreverContrato::reais($ajuste->accrued_interest) . ' de juros proporcionais' : '') . '.';
                break;

            case Acao::ENCERRAR_EMPRESTIMO:
                EncerrarEmprestimo::executar($emprestimo, $entrada['data']);
                $texto = 'Encerramento definido: a parcela final devolve o principal.';
                break;

            case Acao::CANCELAR_EMPRESTIMO:
                CancelarEmprestimo::executar($emprestimo, $entrada['nota'] ?? null);
                $texto = 'Empréstimo cancelado: as parcelas em aberto deixam de ser cobradas.';
                break;

            default:
                throw new DomainException('Ação desconhecida.');
        }

        return [$emprestimo->id, $texto, $evento];
    }

    private static function criarEmprestimo(int $userId, array $entrada): array
    {
        $emprestimo = CriarEmprestimo::executar($userId, ContratoDoAgente::emprestimo($entrada));
        $pagas = (int) ($entrada['parcelas_pagas'] ?? 0);

        // Contrato antigo: as parcelas já pagas são baixadas no próprio vencimento.
        for ($numero = 1; $numero <= $pagas; $numero++) {
            $parcela = self::parcela($emprestimo->refresh(), $numero);
            BaixarParcela::executar($emprestimo, $parcela, ['paid_at' => $parcela->due_date->toDateString()]);
        }

        return [$emprestimo->id, 'Empréstimo registrado.' . ($pagas ? " {$pagas} parcela(s) já paga(s) baixada(s)." : '')];
    }

    private static function parcela(Emprestimo $emprestimo, int $numero): EmprestimoParcela
    {
        return $emprestimo->parcelas()->where('number', $numero)->first()
            ?? throw new DomainException("O empréstimo não tem a parcela {$numero}.");
    }
}
