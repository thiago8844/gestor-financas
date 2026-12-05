<?php

namespace App\Http\Controllers;

use App\Actions\Lotes\DescartarLote;
use App\Actions\Lotes\DesfazerLote;
use App\Actions\Lotes\EfeitoConciliacao;
use App\Actions\Lotes\EfeitoContratos;
use App\Actions\Lotes\EfeitoFatura;
use App\Actions\Lotes\EfetivarLote;
use App\Actions\Lotes\MontarPreviaLote;
use App\Actions\Lotes\SalvarItensLote;
use App\Http\Resources\LoteAgenteResource;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Support\Lotes\RegrasItemLote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Os lotes na tela: o usuário revisa, edita, efetiva, descarta e desfaz. */
class LoteAgenteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $lotes = LoteAgente::with('documento')->where('user_id', $request->user()->id)->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => $lotes->map(LoteAgenteResource::resumo(...))]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $lote = $this->doUsuario($request, $id);
        $itens = $lote->itens()->with(['conta:id,name', 'contaDestino:id,name', 'cartao', 'categoria:id,name'])->get();

        return response()->json([
            'data' => LoteAgenteResource::resumo($lote),
            'itens' => $itens->map(fn (ItemLoteAgente $i) => LoteAgenteResource::item($i)),
            // O efeito só faz sentido antes de gravar: depois, o saldo atual já o inclui.
            'efeito' => match (true) {
                $lote->status !== LoteAgente::RASCUNHO => null,
                $lote->ehFatura() => $lote->cartao ? EfeitoFatura::executar($lote) : null,
                $lote->ehConciliacao() => $lote->conciliacao && !$lote->conciliacao->isFinalizada() ? EfeitoConciliacao::executar($lote) : null,
                $lote->ehContratos() => EfeitoContratos::executar($lote),
                default => MontarPreviaLote::efeito($itens->where('selecionada', true)),
            },
        ]);
    }

    public function atualizarItem(Request $request, int $id, int $item): JsonResponse
    {
        $request->validate(['decisao' => ['sometimes', 'in:' . SalvarItensLote::IMPORTAR . ',' . SalvarItensLote::IGNORAR]]);

        $lote = $this->doUsuario($request, $id);
        $linha = $lote->itens()->findOrFail($item);

        SalvarItensLote::executar($lote, null, [[
            ...$request->only([...RegrasItemLote::CAMPOS, 'decisao']),
            'ref' => $linha->ref,
        ]], peloUsuario: true);

        return $this->show($request, $id);
    }

    /** Total impresso e justificativa de um lote de fatura; finalizar, de um lote de conciliação. */
    public function atualizar(Request $request, int $id): JsonResponse
    {
        $dados = $request->validate([
            'versao' => ['required', 'integer'],
            'total_informado_centavos' => ['sometimes', 'required', 'integer', 'between:-99999999999,99999999999'],
            'justificativa' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'finalizar' => ['sometimes', 'boolean'],
        ]);

        SalvarItensLote::executar(
            $this->doUsuario($request, $id), (int) $dados['versao'], [], peloUsuario: true,
            cabecalho: $request->only(['total_informado_centavos', 'justificativa', 'finalizar']),
        );

        return $this->show($request, $id);
    }

    public function efetivar(Request $request, int $id): JsonResponse
    {
        $dados = $request->validate(['versao' => ['required', 'integer']]);

        return response()->json(EfetivarLote::executar($this->doUsuario($request, $id), (int) $dados['versao']));
    }

    public function descartar(Request $request, int $id): JsonResponse
    {
        $dados = $request->validate(['versao' => ['required', 'integer']]);
        DescartarLote::executar($this->doUsuario($request, $id), (int) $dados['versao']);

        return response()->json(['message' => 'Lote descartado']);
    }

    public function desfazer(Request $request, int $id): JsonResponse
    {
        return response()->json(DesfazerLote::executar($this->doUsuario($request, $id)));
    }

    public function documento(Request $request, int $id)
    {
        $documento = $this->doUsuario($request, $id)->documento;

        abort_unless($documento && Storage::disk('local')->exists($documento->storage_path), 404);

        return Storage::disk('local')->download($documento->storage_path, $documento->original_name);
    }

    private function doUsuario(Request $request, int $id): LoteAgente
    {
        return LoteAgente::where('user_id', $request->user()->id)->findOrFail($id);
    }
}
