<?php

namespace App\Http\Controllers\Agente;

use App\Http\Controllers\Controller;
use App\Models\Transacao;
use App\Support\Agente\Dinheiro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LancamentoController extends Controller
{
    public const POR_PAGINA = 50;

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'data_inicial' => ['nullable', 'date'],
            'data_final' => ['nullable', 'date'],
            'conta_id' => ['nullable', 'integer'],
            'cartao_id' => ['nullable', 'integer'],
            'tipo' => ['nullable', 'in:INCOME,EXPENSE'],
            'valor_centavos' => ['nullable', 'integer', 'min:0'],
            'busca' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        // A data que vale para procurar: pagamento, senão vencimento.
        $data = 'DATE(COALESCE(date, due_date))';

        $pagina = Transacao::with(['categoria:id,name', 'conta:id,name', 'cartao:id,name'])
            ->where('user_id', $request->user()->id)
            ->when($filtros['data_inicial'] ?? null, fn ($q, $d) => $q->whereRaw("$data >= ?", [substr($d, 0, 10)]))
            ->when($filtros['data_final'] ?? null, fn ($q, $d) => $q->whereRaw("$data <= ?", [substr($d, 0, 10)]))
            ->when($filtros['conta_id'] ?? null, fn ($q, $id) => $q->where('account_id', $id))
            ->when($filtros['cartao_id'] ?? null, fn ($q, $id) => $q->where('card_id', $id))
            ->when($filtros['tipo'] ?? null, fn ($q, $tipo) => $q->where('type', $tipo))
            ->when(isset($filtros['valor_centavos']), function ($q) use ($filtros) {
                $valor = $filtros['valor_centavos'] / 100;
                $q->whereBetween('amount', [$valor - 0.004, $valor + 0.004]);
            })
            ->when($filtros['busca'] ?? null, fn ($q, $busca) => $q->where('description', 'like', "%{$busca}%"))
            ->orderByRaw("$data DESC")
            ->orderByDesc('id')
            ->paginate(self::POR_PAGINA);

        return response()->json([
            'data' => collect($pagina->items())->map(fn (Transacao $t) => [
                'id' => $t->id,
                'tipo' => $t->type->value,
                'status' => $t->status->value,
                'valor_centavos' => Dinheiro::centavos($t->amount),
                'data' => $t->date?->toDateString(),
                'vencimento' => $t->due_date?->toDateString(),
                'competencia' => $t->accrual_date?->toDateString(),
                'descricao' => $t->description,
                'conta' => $t->conta?->name,
                'cartao' => $t->cartao?->name,
                'categoria' => $t->categoria?->name,
            ]),
            'pagina' => $pagina->currentPage(),
            'paginas' => $pagina->lastPage(),
            'total' => $pagina->total(),
        ]);
    }
}
