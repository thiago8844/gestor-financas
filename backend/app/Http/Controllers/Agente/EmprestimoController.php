<?php

namespace App\Http\Controllers\Agente;

use App\Http\Controllers\Controller;
use App\Http\Requests\Emprestimos\EmprestimoRequest;
use App\Models\Emprestimo;
use App\Models\EmprestimoAjuste;
use App\Models\EmprestimoParcela;
use App\Support\Agente\Dinheiro;
use App\Support\Agente\ErroAgente;
use App\Support\Emprestimos\CalculadoraAjuste;
use App\Support\Emprestimos\ContratoEmprestimo;
use App\Support\Emprestimos\GeradorCronograma;
use App\Support\Lotes\ContratoDoAgente;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** Leitura e simulação de empréstimos: nada aqui grava. Registrar e mudar passa pelo lote de contratos. */
class EmprestimoController extends Controller
{
    private const HISTORICO = 20;

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'direcao' => ['nullable', 'in:TOMADO,CONCEDIDO'],
            'situacao' => ['nullable', 'in:ATIVO,QUITADO,CANCELADO'],
        ]);

        $emprestimos = Emprestimo::with(['parcelas', 'ajustes', 'conta:id,name'])
            ->where('user_id', $request->user()->id)
            ->when($filtros['direcao'] ?? null, fn ($q, $d) => $q->where('direction', $d))
            ->when($filtros['situacao'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $emprestimos->map(self::resumo(...))]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $emprestimo = $this->doUsuario($request, $id);

        return response()->json([
            'data' => self::resumo($emprestimo),
            'condicoes_editaveis' => $emprestimo->contratoEditavel(),
            'parcelas' => $emprestimo->parcelas->map(fn (EmprestimoParcela $p) => [
                'numero' => $p->number,
                'vencimento' => $p->due_date->toDateString(),
                'principal_centavos' => Dinheiro::centavos($p->principal_amount),
                'juros_centavos' => Dinheiro::centavos($p->interest_amount),
                'valor_centavos' => Dinheiro::centavos($p->expected_amount),
                'pago_centavos' => Dinheiro::centavos($p->paid_amount),
                'restante_centavos' => Dinheiro::centavos($p->restante()),
                'pago_em' => $p->paid_at?->toDateString(),
                'situacao' => $p->status->value,
                'dias_em_atraso' => $p->diasEmAtraso(),
            ]),
            'ajustes' => $emprestimo->ajustes->map(fn (EmprestimoAjuste $a) => [
                'tipo' => $a->type, 'data' => $a->date->toDateString(), 'valor_centavos' => Dinheiro::centavos($a->amount),
                'saldo_antes_centavos' => Dinheiro::centavos($a->balance_before),
                'saldo_depois_centavos' => Dinheiro::centavos($a->balance_after),
            ]),
            'historico' => $emprestimo->eventos()->limit(self::HISTORICO)->get()
                ->map(fn ($e) => ['quando' => $e->created_at->toDateString(), 'texto' => $e->message]),
        ]);
    }

    /** Um contrato novo (cronograma) ou, com emprestimo_id, uma amortização ou aumento num que já existe. */
    public function simular(Request $request): JsonResponse
    {
        return $request->filled('emprestimo_id') ? $this->simularAjuste($request) : $this->simularContrato($request);
    }

    private function simularContrato(Request $request): JsonResponse
    {
        $dados = ContratoDoAgente::emprestimo($request->all());
        // O nome não muda o cálculo: dá para simular antes de saber com quem.
        $dados += ['counterparty' => 'Simulação', 'direction' => 'TOMADO'];
        unset($dados['movimentar_conta']);

        $formulario = (new EmprestimoRequest())->merge($dados);
        $formulario->setUserResolver(fn () => $request->user());
        Validator::make($dados, $formulario->rules())->validate();

        try {
            $contrato = ContratoEmprestimo::dosDados($dados);
            $parcelas = (new GeradorCronograma())->gerar($contrato);
        } catch (InvalidArgumentException $erro) {
            throw new ErroAgente('SIMULACAO_RECUSADA', $erro->getMessage());
        }

        $soma = fn (string $campo) => Dinheiro::centavos(array_sum(array_column($parcelas, $campo)));

        return response()->json([
            'prazo_aberto' => $contrato->prazoAberto(),
            'total_juros_centavos' => $soma('valor_juros'),
            'total_a_pagar_centavos' => $soma('valor_previsto'),
            'parcelas' => array_map(self::parcelaSimulada(...), $parcelas),
        ]);
    }

    private function simularAjuste(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'emprestimo_id' => ['required', 'integer'],
            'tipo' => ['required', Rule::in(['AMORTIZAR', 'AUMENTAR'])],
            'valor_centavos' => ['required', 'integer', 'min:1', 'max:99999999999'],
            'data' => ['nullable', 'date_format:Y-m-d'],
            'modo' => ['nullable', Rule::in([CalculadoraAjuste::MANTER_PRAZO, CalculadoraAjuste::MANTER_PARCELA])],
            'parcelas' => ['nullable', 'integer', 'min:1', 'max:600'],
        ]);
        $emprestimo = $this->doUsuario($request, (int) $dados['emprestimo_id']);
        $calculadora = new CalculadoraAjuste();

        try {
            $plano = $calculadora->calcular(
                $emprestimo,
                $dados['tipo'] === 'AMORTIZAR' ? EmprestimoAjuste::AMORTIZACAO : EmprestimoAjuste::AUMENTO,
                $dados['valor_centavos'] / 100,
                Carbon::parse($dados['data'] ?? now()),
                $dados['modo'] ?? CalculadoraAjuste::MANTER_PRAZO,
                $dados['parcelas'] ?? null,
            );
        } catch (DomainException $erro) {
            throw new ErroAgente('SIMULACAO_RECUSADA', $erro->getMessage());
        }

        $resumo = $calculadora->resumo($emprestimo, $plano);
        $centavos = fn (string $campo) => $resumo[$campo] === null ? null : Dinheiro::centavos($resumo[$campo]);

        return response()->json([
            'saldo_antes_centavos' => $centavos('balance_before'),
            'saldo_depois_centavos' => $centavos('balance_after'),
            'juros_proporcionais_centavos' => $centavos('accrued_interest'),
            'valor_a_lancar_centavos' => $centavos('amount_to_post'),
            'parcelas_antes' => $resumo['installments_before'],
            'parcelas_depois' => $resumo['installments_after'],
            'proxima_antes_centavos' => $centavos('next_amount_before'),
            'proxima_depois_centavos' => $centavos('next_amount_after'),
            'fim_antes' => $resumo['end_date_before'],
            'fim_depois' => $resumo['end_date_after'],
            'juros_antes_centavos' => $centavos('interest_before'),
            'juros_depois_centavos' => $centavos('interest_after'),
            'parcelas' => array_map(self::parcelaSimulada(...), $plano['novas']),
        ]);
    }

    private static function parcelaSimulada(array $p): array
    {
        return [
            'numero' => $p['numero'], 'vencimento' => $p['vencimento']->toDateString(),
            'principal_centavos' => Dinheiro::centavos($p['valor_principal']),
            'juros_centavos' => Dinheiro::centavos($p['valor_juros']),
            'valor_centavos' => Dinheiro::centavos($p['valor_previsto']),
        ];
    }

    private static function resumo(Emprestimo $e): array
    {
        $abertas = $e->parcelas->filter(fn (EmprestimoParcela $p) => $p->emAberto())->values();
        $proxima = $abertas->first();

        return [
            'id' => $e->id,
            'direcao' => $e->direction->value,
            'contraparte' => $e->counterparty,
            'descricao' => $e->description,
            'valor_centavos' => Dinheiro::centavos($e->principal),
            'saldo_devedor_centavos' => Dinheiro::centavos($e->saldoPrincipal()),
            'data' => $e->contract_date->toDateString(),
            'modalidade' => $e->modality->value,
            'tipo_juros' => $e->interest_type->value,
            'taxa' => (float) $e->rate,
            'periodo_taxa' => $e->rate_period->value,
            'frequencia' => $e->frequency->value,
            'parcelas' => $e->installments,
            'situacao' => $e->status->value,
            'conta_id' => $e->account_id,
            'conta' => $e->conta?->name,
            'category_id' => $e->category_id,
            'observacoes' => $e->notes,
            'parcelas_abertas' => $abertas->count(),
            'parcelas_atrasadas' => $abertas->filter(fn (EmprestimoParcela $p) => $p->atrasada())->count(),
            'proxima_parcela' => $proxima ? [
                'numero' => $proxima->number, 'vencimento' => $proxima->due_date->toDateString(),
                'restante_centavos' => Dinheiro::centavos($proxima->restante()),
            ] : null,
        ];
    }

    private function doUsuario(Request $request, int $id): Emprestimo
    {
        return Emprestimo::with(['parcelas', 'ajustes', 'conta:id,name'])->where('user_id', $request->user()->id)->find($id)
            ?? throw new ErroAgente('NAO_ENCONTRADO', 'Empréstimo não encontrado.', 404);
    }
}
