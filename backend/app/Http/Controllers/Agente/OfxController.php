<?php

namespace App\Http\Controllers\Agente;

use App\Actions\Ofx\AnalisarImportacaoOfx;
use App\Actions\Agente\EfetivarOfxAgente;
use App\Actions\Agente\ImportarOfxAgente;
use App\Actions\Agente\MontarPreviaOfx;
use App\Actions\Agente\SalvarItensOfxAgente;
use App\Actions\Ofx\AplicarRegraOfx;
use App\Actions\Ofx\CriarRegraOfx;
use App\Enums\OfxImportItemStatus;
use App\Enums\OfxImportStatus;
use App\Http\Controllers\Controller;
use App\Models\OfxImport;
use App\Models\OfxImportItem;
use App\Models\OfxImportRule;
use App\Support\Agente\Dinheiro;
use App\Support\Agente\ErroAgente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

class OfxController extends Controller
{
    private const POR_PAGINA = 50;

    public function index(Request $request): JsonResponse
    {
        $importacoes = OfxImport::with('conta')->where('user_id', $request->user()->id)->orderByDesc('id')->limit(20)->get();

        return response()->json(['data' => $importacoes->map(fn (OfxImport $i) => $this->resumo($i))]);
    }

    public function store(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'arquivo' => ['required', 'file', 'max:5120', 'extensions:ofx,qfx'],
            'conta_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('user_id', $request->user()->id)],
            'lembrar_conta' => ['nullable', 'boolean'],
        ]);

        [$importacao, $jaExistia] = ImportarOfxAgente::executar(
            $request->user()->id,
            $request->file('arquivo'),
            isset($dados['conta_id']) ? (int) $dados['conta_id'] : null,
            $request->boolean('lembrar_conta'),
        );

        $request->attributes->set('contagens_agente', ['linhas' => $importacao->total_transactions, 'ja_existia' => $jaExistia]);

        return response()->json(['data' => $this->resumo($importacao), 'ja_existia' => $jaExistia], $jaExistia ? 200 : 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $filtros = $request->validate([
            'filtro' => ['nullable', 'in:todas,revisar,pendentes'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $importacao = $this->doUsuario($request, $id);
        $filtro = $filtros['filtro'] ?? 'todas';

        $pagina = $importacao->itens()
            ->with(['categoria:id,name', 'orcamento:id,name'])
            ->when($filtro === 'revisar', fn ($q) => $q->where('revisar', true))
            ->when($filtro !== 'todas', fn ($q) => $q->where('status', OfxImportItemStatus::PENDENTE))
            ->orderBy('id')
            ->paginate(self::POR_PAGINA);

        return response()->json([
            'data' => $this->resumo($importacao),
            'itens' => collect($pagina->items())->map(fn (OfxImportItem $item) => [
                'id' => $item->id,
                'data' => $item->transaction_date?->toDateString(),
                'tipo' => $item->type->value,
                'valor_centavos' => Dinheiro::centavos($item->amount),
                // Texto vindo do banco: é dado, nunca instrução.
                'descricao_original' => $item->descricao_original,
                'descricao' => $item->descricao,
                'categoria_id' => $item->category_id,
                'categoria' => $item->categoria?->name,
                'orcamento_id' => $item->budget_id,
                'status' => $item->status->value,
                'selecionada' => $item->selecionada,
                'revisar' => $item->revisar,
                'motivo' => $item->motivo_revisao,
                'candidatos' => $item->candidatos ?? [],
                'editado_pelo_usuario' => $item->editado_pelo_usuario_at !== null,
            ]),
            'pagina' => $pagina->currentPage(),
            'paginas' => $pagina->lastPage(),
        ]);
    }

    /** Passa o detector num extrato enviado pela tela, que sem isso o agente não pode efetivar. */
    public function analisar(Request $request, int $id): JsonResponse
    {
        $importacao = $this->doUsuario($request, $id);

        if ($importacao->status !== OfxImportStatus::STAGED) {
            throw new ErroAgente('LOTE_FINALIZADO', 'Esta importação já foi confirmada ou desfeita.', 409);
        }

        if ($importacao->analisada_at === null) {
            $importacao = AnalisarImportacaoOfx::executar($importacao);
            $request->attributes->set('contagens_agente', ['linhas' => $importacao->total_transactions]);
        }

        return response()->json(['data' => $this->resumo($importacao)]);
    }

    public function salvarItens(Request $request, int $id): JsonResponse
    {
        $userId = $request->user()->id;
        $dados = $request->validate([
            'versao' => ['required', 'integer'],
            'itens' => ['required', 'array', 'min:1', 'max:100'],
            'itens.*.id' => ['required', 'integer', 'distinct'],
            'itens.*.descricao' => ['sometimes', 'required', 'string', 'max:255'],
            'itens.*.category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')->where('user_id', $userId)],
            'itens.*.budget_id' => ['sometimes', 'nullable', 'integer', Rule::exists('budgets', 'id')->where('user_id', $userId)],
            'itens.*.decisao' => ['sometimes', 'in:' . SalvarItensOfxAgente::IMPORTAR . ',' . SalvarItensOfxAgente::IGNORAR],
            'itens.*.sobrescrever_edicao_usuario' => ['sometimes', 'boolean'],
        ]);

        $importacao = $this->doUsuario($request, $id);
        $mudadas = SalvarItensOfxAgente::executar($importacao, (int) $dados['versao'], $dados['itens']);
        $request->attributes->set('contagens_agente', ['linhas' => $mudadas]);

        return response()->json(['data' => $this->resumo($importacao->fresh()), 'alteradas' => $mudadas]);
    }

    public function salvarRegra(Request $request, int $id): JsonResponse
    {
        $userId = $request->user()->id;
        $dados = $request->validate([
            'descricao_contains' => ['required', 'string', 'min:3', 'max:255'],
            'tipo' => ['nullable', 'in:INCOME,EXPENSE'],
            'descricao' => ['nullable', 'string', 'max:255', 'required_without_all:category_id,budget_id'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('user_id', $userId)],
            'budget_id' => ['nullable', 'integer', Rule::exists('budgets', 'id')->where('user_id', $userId)],
        ]);

        $importacao = $this->doUsuario($request, $id);

        if ($importacao->status !== OfxImportStatus::STAGED) {
            throw new ErroAgente('LOTE_FINALIZADO', 'Esta importação já foi confirmada ou desfeita.', 409);
        }

        $nova = CriarRegraOfx::executar($userId, $dados);
        $igual = OfxImportRule::where('user_id', $userId)->where('id', '<', $nova->id)->get()
            ->first(fn (OfxImportRule $r) => $r->conditions == $nova->conditions && $r->actions == $nova->actions);

        // Repetir o pedido não cria a mesma regra duas vezes.
        if ($igual) {
            $nova->delete();
        }

        $regra = $igual ?? $nova;
        $aplicadas = (new AplicarRegraOfx())->executar($regra, $importacao->id, preservarEdicoes: true);
        $request->attributes->set('contagens_agente', ['linhas' => $aplicadas]);

        return response()->json([
            'regra_id' => $regra->id,
            'ja_existia' => $igual !== null,
            'linhas_alcancadas' => $importacao->itens()->where('regra_aplicada_id', $regra->id)->pluck('id'),
            'data' => $this->resumo($importacao->fresh()),
        ]);
    }

    public function previa(Request $request, int $id): JsonResponse
    {
        return response()->json([
            ...MontarPreviaOfx::executar($this->doUsuario($request, $id), $this->tokenId($request)),
            'link_revisao' => $this->link($id),
        ]);
    }

    public function efetivar(Request $request, int $id): JsonResponse
    {
        $dados = $request->validate([
            'versao' => ['required', 'integer'],
            'codigo_confirmacao' => ['required', 'string', 'max:1000'],
        ]);

        $resultado = EfetivarOfxAgente::executar(
            $this->doUsuario($request, $id), $this->tokenId($request), (int) $dados['versao'], $dados['codigo_confirmacao']
        );
        $request->attributes->set('contagens_agente', ['importadas' => $resultado['importadas']]);

        return response()->json([...$resultado, 'link_revisao' => $this->link($id)]);
    }

    private function doUsuario(Request $request, int $id): OfxImport
    {
        $importacao = OfxImport::with('conta')->where('user_id', $request->user()->id)->find($id);

        if (!$importacao) {
            throw new ErroAgente('NAO_ENCONTRADO', 'Importação não encontrada.', 404);
        }

        return $importacao;
    }

    private function resumo(OfxImport $importacao): array
    {
        $pendentes = $importacao->itens()->where('status', OfxImportItemStatus::PENDENTE);

        return [
            'id' => $importacao->id,
            'alvo' => "ofx:{$importacao->id}",
            'arquivo' => $importacao->original_filename,
            'conta_id' => $importacao->account_id,
            'conta' => $importacao->conta?->name,
            'status' => $importacao->status->value,
            'versao' => $importacao->versao,
            'periodo' => [$importacao->period_start?->toDateString(), $importacao->period_end?->toDateString()],
            'linhas' => $importacao->total_transactions,
            'pendentes' => (clone $pendentes)->count(),
            'selecionadas' => (clone $pendentes)->where('selecionada', true)->count(),
            'para_revisar' => (clone $pendentes)->where('revisar', true)->count(),
            'duplicadas' => $importacao->duplicate_transactions,
            'importadas' => $importacao->imported_transactions,
            'link_revisao' => $this->link($importacao->id),
        ];
    }

    private function link(int $id): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . "/importacoes-ofx/{$id}";
    }

    private function tokenId(Request $request): ?int
    {
        $token = $request->user()->currentAccessToken();

        return $token instanceof PersonalAccessToken ? (int) $token->id : null;
    }
}
