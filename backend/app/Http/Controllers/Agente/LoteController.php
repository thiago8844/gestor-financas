<?php

namespace App\Http\Controllers\Agente;

use App\Actions\Agente\ResumirConciliacao;
use App\Actions\Lotes\DescartarLote;
use App\Actions\Lotes\DesfazerLote;
use App\Actions\Lotes\EfeitoFatura;
use App\Actions\Lotes\EfetivarLote;
use App\Actions\Lotes\MontarPreviaLote;
use App\Actions\Lotes\SalvarItensLote;
use App\Http\Controllers\Controller;
use App\Http\Resources\LoteAgenteResource;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Support\Agente\ErroAgente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

class LoteController extends Controller
{
    private const POR_PAGINA = 50;

    public function index(Request $request): JsonResponse
    {
        $lotes = LoteAgente::with('documento')->where('user_id', $request->user()->id)->orderByDesc('id')->limit(20)->get();

        return response()->json(['data' => $lotes->map(LoteAgenteResource::resumo(...))]);
    }

    public function store(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $dados = $request->validate([
            'ref_cliente' => ['required', 'string', 'max:100'],
            'titulo' => ['nullable', 'string', 'max:255'],
            'documento_id' => ['nullable', 'integer', Rule::exists('agent_documents', 'id')->where('user_id', $userId)],
            'tipo' => ['nullable', 'in:' . implode(',', [LoteAgente::AVULSO, LoteAgente::FATURA, LoteAgente::CONTRATOS])],
            'cartao_id' => ['required_if:tipo,FATURA', 'prohibited_unless:tipo,FATURA', 'integer', Rule::exists('cards', 'id')->where('user_id', $userId)],
            'mes_referencia' => ['required_if:tipo,FATURA', 'prohibited_unless:tipo,FATURA', 'date_format:Y-m'],
            'total_informado_centavos' => ['required_if:tipo,FATURA', 'prohibited_unless:tipo,FATURA', 'integer', 'between:-99999999999,99999999999'],
        ]);

        // Repetir a mesma ref devolve o lote já aberto, em qualquer estado.
        $lote = LoteAgente::createOrFirst(
            ['user_id' => $userId, 'ref_cliente' => $dados['ref_cliente']],
            [
                'titulo' => $dados['titulo'] ?? null,
                'document_id' => $dados['documento_id'] ?? null,
                'tipo' => $dados['tipo'] ?? LoteAgente::AVULSO,
                'card_id' => $dados['cartao_id'] ?? null,
                'mes_referencia' => isset($dados['mes_referencia']) ? $dados['mes_referencia'] . '-01' : null,
                'total_informado_centavos' => $dados['total_informado_centavos'] ?? null,
            ],
        );

        return response()->json(
            [
                'data' => LoteAgenteResource::resumo($lote),
                'ja_existia' => !$lote->wasRecentlyCreated,
                ...$this->conferencia($lote),
            ],
            $lote->wasRecentlyCreated ? 201 : 200
        );
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $filtros = $request->validate([
            'filtro' => ['nullable', 'in:todas,revisar,pendentes'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $lote = $this->doUsuario($request, $id);

        $pagina = $lote->itens()
            ->with(['conta:id,name', 'contaDestino:id,name', 'cartao:id,name', 'categoria:id,name'])
            ->when(($filtros['filtro'] ?? null) === 'revisar', fn ($q) => $q->where('revisar', true))
            ->paginate(self::POR_PAGINA);

        return response()->json([
            'data' => LoteAgenteResource::resumo($lote),
            'itens' => collect($pagina->items())->map(fn (ItemLoteAgente $i) => LoteAgenteResource::item($i)),
            'pagina' => $pagina->currentPage(),
            'paginas' => $pagina->lastPage(),
            ...$this->conferencia($lote),
            ...($lote->ehConciliacao() && $lote->conciliacao
                ? ['conciliacao' => ResumirConciliacao::executar($lote->conciliacao, (int) ($filtros['page'] ?? 1))] : []),
        ]);
    }

    public function salvarItens(Request $request, int $id): JsonResponse
    {
        $dados = $request->validate([
            'versao' => ['required', 'integer'],
            'itens' => ['required_without_all:total_informado_centavos,justificativa,finalizar', 'array', 'max:100'],
            'finalizar' => ['sometimes', 'boolean'],
            'total_informado_centavos' => ['sometimes', 'required', 'integer', 'between:-99999999999,99999999999'],
            'justificativa' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'itens.*.ref' => ['required', 'string', 'max:100', 'distinct'],
            'itens.*.decisao' => ['sometimes', 'in:' . SalvarItensLote::IMPORTAR . ',' . SalvarItensLote::IGNORAR],
            'itens.*.sobrescrever_edicao_usuario' => ['sometimes', 'boolean'],
        ]);

        $lote = $this->doUsuario($request, $id);
        // Os campos de cada item são validados por ação, em RegrasItemLote.
        $mudados = SalvarItensLote::executar(
            $lote, (int) $dados['versao'], array_values($request->input('itens', [])),
            cabecalho: $request->only(['total_informado_centavos', 'justificativa', 'finalizar']),
        );
        $request->attributes->set('contagens_agente', ['linhas' => $mudados]);

        return response()->json([
            'data' => LoteAgenteResource::resumo($lote->fresh()),
            'alterados' => $mudados,
            'refs_para_revisar' => $lote->itens()->where('revisar', true)->pluck('ref'),
        ]);
    }

    public function descartar(Request $request, int $id): JsonResponse
    {
        $dados = $request->validate(['versao' => ['required', 'integer']]);
        $lote = $this->doUsuario($request, $id);
        DescartarLote::executar($lote, (int) $dados['versao']);

        return response()->json(['data' => LoteAgenteResource::resumo($lote->fresh())]);
    }

    public function previa(Request $request, int $id): JsonResponse
    {
        $lote = $this->doUsuario($request, $id);

        return response()->json([
            ...MontarPreviaLote::executar($lote, $this->tokenId($request)),
            'link_revisao' => LoteAgenteResource::link($lote),
        ]);
    }

    public function efetivar(Request $request, int $id): JsonResponse
    {
        $dados = $request->validate([
            'versao' => ['required', 'integer'],
            'codigo_confirmacao' => ['required', 'string', 'max:1000'],
        ]);
        $lote = $this->doUsuario($request, $id);

        $resultado = EfetivarLote::executar($lote, (int) $dados['versao'], [
            'codigo' => $dados['codigo_confirmacao'], 'token_id' => $this->tokenId($request),
        ]);
        $request->attributes->set('contagens_agente', ['lancamentos' => $resultado['lancamentos']]);

        return response()->json([...$resultado, 'link_revisao' => LoteAgenteResource::link($lote)]);
    }

    public function desfazer(Request $request, int $id): JsonResponse
    {
        $lote = $this->doUsuario($request, $id);
        $resultado = DesfazerLote::executar($lote);
        $request->attributes->set('contagens_agente', ['removidos' => $resultado['removidos']]);

        return response()->json([...$resultado, 'link_revisao' => LoteAgenteResource::link($lote)]);
    }

    /** Num rascunho de fatura, como ela está no app e se o total fecha. */
    private function conferencia(LoteAgente $lote): array
    {
        return $lote->ehFatura() && $lote->status === LoteAgente::RASCUNHO && $lote->cartao
            ? ['conferencia' => EfeitoFatura::executar($lote)]
            : [];
    }

    private function doUsuario(Request $request, int $id): LoteAgente
    {
        $lote = LoteAgente::where('user_id', $request->user()->id)->find($id);

        if (!$lote) {
            throw new ErroAgente('NAO_ENCONTRADO', 'Lote não encontrado.', 404);
        }

        return $lote;
    }

    private function tokenId(Request $request): ?int
    {
        $token = $request->user()->currentAccessToken();

        return $token instanceof PersonalAccessToken ? (int) $token->id : null;
    }
}
