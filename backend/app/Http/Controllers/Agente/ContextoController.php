<?php

namespace App\Http\Controllers\Agente;

use App\Http\Controllers\Controller;
use App\Models\Cartao;
use App\Models\Categoria;
use App\Models\Conta;
use App\Models\OfxImportRule;
use App\Models\Orcamento;
use App\Support\Agente\Habilidades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Nomes e IDs que o agente precisa para preencher rascunhos. Sem saldos: só o necessário. */
class ContextoController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $userId = $request->user()->id;

        return response()->json([
            'hoje' => now()->toDateString(),
            'pode_efetivar' => $request->user()->tokenCan(Habilidades::EFETIVAR),
            'contas' => Conta::where('user_id', $userId)->orderBy('name')->get()->map(fn (Conta $c) => [
                'id' => $c->id, 'nome' => $c->name, 'tipo' => $c->role, 'instituicao' => $c->instituicao,
                'moeda' => $c->currency, 'ativa' => (bool) $c->active,
            ]),
            'cartoes' => Cartao::where('user_id', $userId)->orderBy('name')->get()->map(fn (Cartao $c) => [
                'id' => $c->id, 'nome' => $c->name, 'conta_id' => $c->account_id,
                'dia_fechamento' => $c->closing_day, 'dia_vencimento' => $c->due_day, 'ativo' => (bool) $c->active,
            ]),
            'categorias' => Categoria::where('user_id', $userId)->orderBy('name')->get()
                ->map(fn (Categoria $c) => ['id' => $c->id, 'nome' => $c->name]),
            'orcamentos' => Orcamento::where('user_id', $userId)->orderBy('name')->get()
                ->map(fn (Orcamento $o) => ['id' => $o->id, 'nome' => $o->name, 'ativo' => (bool) $o->active]),
            'regras' => OfxImportRule::where('user_id', $userId)->where('active', true)->orderBy('id')->get()
                ->map(fn (OfxImportRule $r) => ['id' => $r->id, 'condicoes' => $r->conditions, 'acoes' => $r->actions]),
        ]);
    }
}
