<?php

namespace App\Http\Controllers\Agente;

use App\Actions\Recorrencias\VincularLancamentosRecorrencia;
use App\Http\Controllers\Controller;
use App\Models\RecorrenciaTransacao;
use App\Models\Transacao;
use App\Support\Agente\Dinheiro;
use App\Support\Agente\ErroAgente;
use App\Support\Lotes\AgendaRecorrencia;
use App\Support\Lotes\ContratoDoAgente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Leitura das recorrências. Criar e mudar passa pelo lote de contratos. */
class RecorrenciaController extends Controller
{
    private const PROXIMAS = 6;
    private const LANCAMENTOS = 30;

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate(['ativa' => ['nullable', 'boolean'], 'natureza' => ['nullable', 'in:DESPESA,RECEITA']]);

        $recorrencias = RecorrenciaTransacao::with(['conta:id,name', 'cartao:id,name', 'categoria:id,name'])
            ->where('user_id', $request->user()->id)
            ->when(isset($filtros['ativa']), fn ($q) => $q->where('active', (bool) $filtros['ativa']))
            ->when($filtros['natureza'] ?? null, fn ($q, $n) => $q->where('type', ContratoDoAgente::NATUREZAS[$n]))
            ->orderByDesc('active')->orderBy('next_run_date')->orderBy('id')
            ->get();

        return response()->json(['data' => $recorrencias->map(self::resumo(...))]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $filtros = $request->validate(['busca' => ['nullable', 'string', 'max:100']]);
        $recorrencia = RecorrenciaTransacao::where('user_id', $request->user()->id)->find($id)
            ?? throw new ErroAgente('NAO_ENCONTRADO', 'Recorrência não encontrada.', 404);

        $proximas = $recorrencia->active
            ? AgendaRecorrencia::datas($recorrencia, $recorrencia->next_run_date, fn () => true, self::PROXIMAS)
            : [];
        $lancamentos = fn ($consulta) => $consulta->orderByRaw('DATE(COALESCE(accrual_date, date, due_date)) DESC')
            ->limit(self::LANCAMENTOS)->get()->map(self::lancamento(...));

        return response()->json([
            'data' => self::resumo($recorrencia),
            'proximas_ocorrencias' => array_map(fn ($d) => $d->toDateString(), $proximas),
            'lancamentos_vinculados' => $lancamentos($recorrencia->transacoes()),
            'candidatos_a_vincular' => $lancamentos(VincularLancamentosRecorrencia::elegiveis($recorrencia)
                ->when($filtros['busca'] ?? null, fn ($q, $busca) => $q->where('description', 'like', "%{$busca}%"))),
        ]);
    }

    private static function resumo(RecorrenciaTransacao $r): array
    {
        return [
            'id' => $r->id,
            'descricao' => $r->description,
            'natureza' => array_search($r->type->value, ContratoDoAgente::NATUREZAS, true),
            'valor_centavos' => $r->amount === null ? null : Dinheiro::centavos($r->amount),
            'conta_id' => $r->card_id ? null : $r->account_id,
            'conta' => $r->card_id ? null : $r->conta?->name,
            'cartao_id' => $r->card_id,
            'cartao' => $r->cartao?->name,
            'category_id' => $r->category_id,
            'categoria' => $r->categoria?->name,
            'nasce_paga' => !$r->card_id && $r->default_status->value === 'PAID',
            'frequencia' => array_search($r->frequency->value, ContratoDoAgente::FREQUENCIAS_RECORRENCIA, true),
            'intervalo' => $r->interval,
            'dias_semana' => $r->days_of_week,
            'dia_mes' => $r->day_of_month,
            'mes' => $r->month_of_year,
            'data_inicio' => $r->start_date->toDateString(),
            'data_fim' => $r->end_date?->toDateString(),
            'proxima_geracao' => $r->active ? $r->next_run_date->toDateString() : null,
            // Vencidas que ainda não viraram lançamento.
            'a_lancar' => $r->active
                ? count(AgendaRecorrencia::datas($r, $r->next_run_date, fn ($d) => $d->lte(now()), AgendaRecorrencia::MAXIMO_ATRASADAS))
                : 0,
            'ativa' => $r->active,
        ];
    }

    private static function lancamento(Transacao $t): array
    {
        return [
            'id' => $t->id,
            'data' => ($t->accrual_date ?? $t->date ?? $t->due_date)?->toDateString(),
            'valor_centavos' => $t->amount === null ? null : Dinheiro::centavos($t->amount),
            'status' => $t->status->value,
            'descricao' => $t->description,
        ];
    }
}
