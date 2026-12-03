<?php

namespace App\Http\Controllers\Agente;

use App\Actions\Agente\AbrirLoteConciliacao;
use App\Actions\Agente\GuardarDocumentoAgente;
use App\Actions\Agente\ResumirConciliacao;
use App\Actions\Conciliacao\Exceptions\ConciliacaoException;
use App\Actions\Conciliacao\IniciarConciliacao;
use App\Http\Controllers\Controller;
use App\Http\Resources\LoteAgenteResource;
use App\Models\Conciliacao;
use App\Models\Conta;
use App\Support\Agente\ErroAgente;
use App\Support\Ofx\Exceptions\OfxParseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConciliacaoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $conciliacoes = Conciliacao::with('conta:id,name')->where('user_id', $request->user()->id)
            ->orderByDesc('reference_month')->orderByDesc('id')->limit(24)->get();

        return response()->json(['data' => $conciliacoes->map(fn (Conciliacao $c) => [
            'id' => $c->id, 'conta_id' => $c->account_id, 'conta' => $c->conta?->name,
            'mes' => $c->reference_month->format('Y-m'), 'status' => $c->status,
        ])]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $dados = $request->validate(['page' => ['nullable', 'integer', 'min:1']]);

        return response()->json(['data' => ResumirConciliacao::executar($this->doUsuario($request, $id), (int) ($dados['page'] ?? 1))]);
    }

    /**
     * Com arquivo: abre ou atualiza a conciliação do mês (os vínculos seguros são gravados na hora,
     * sem criar nem mudar valor). Com `conciliacao_id`: retoma uma já aberta. Devolve o rascunho
     * onde entram as propostas.
     */
    public function store(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $dados = $request->validate([
            'arquivo' => ['required_without:conciliacao_id', 'file', 'max:5120', 'extensions:ofx,qfx'],
            'conciliacao_id' => ['nullable', 'integer'],
            'conta_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('user_id', $userId)],
            'mes' => ['nullable', 'date_format:Y-m'],
            'lembrar_conta' => ['nullable', 'boolean'],
        ]);
        $importacao = [];
        $documentoId = null;

        if ($arquivo = $request->file('arquivo')) {
            try {
                $resultado = IniciarConciliacao::executar(
                    $userId, $arquivo, $request->integer('conta_id') ?: null, $dados['mes'] ?? null, $request->boolean('lembrar_conta')
                );
            } catch (ConciliacaoException $e) {
                throw self::erro($e, $userId);
            } catch (OfxParseException $e) {
                throw new ErroAgente('ARQUIVO_INVALIDO', $e->getMessage());
            }

            $conciliacao = $resultado['conciliacao'];
            $importacao = ['importacao' => collect($resultado)->except('conciliacao')->all()];
            $documentoId = GuardarDocumentoAgente::executar($userId, $arquivo)->id;
        } else {
            $conciliacao = $this->doUsuario($request, (int) $dados['conciliacao_id']);
        }

        $lote = AbrirLoteConciliacao::executar($conciliacao, $documentoId);
        $request->attributes->set('contagens_agente', ['linhas' => $importacao['importacao']['novas'] ?? 0]);

        return response()->json([
            'data' => LoteAgenteResource::resumo($lote),
            'conciliacao' => ResumirConciliacao::executar($conciliacao),
            ...$importacao,
        ], $lote->wasRecentlyCreated ? 201 : 200);
    }

    private static function erro(ConciliacaoException $e, int $userId): ErroAgente
    {
        if (!empty($e->dados['necessita_conta'])) {
            return new ErroAgente('CONTA_NAO_IDENTIFICADA', $e->getMessage() . ' Envie novamente informando conta_id.', 422, [
                'contas' => Conta::where('user_id', $userId)->orderBy('name')->get()
                    ->map(fn (Conta $c) => ['id' => $c->id, 'nome' => $c->name])->all(),
            ]);
        }

        return new ErroAgente($e->status === 409 ? 'CONCILIACAO_FINALIZADA' : 'CONCILIACAO_RECUSADA', $e->getMessage(), $e->status, $e->dados);
    }

    private function doUsuario(Request $request, int $id): Conciliacao
    {
        return Conciliacao::with('conta:id,name')->where('user_id', $request->user()->id)->find($id)
            ?? throw new ErroAgente('NAO_ENCONTRADO', 'Conciliação não encontrada.', 404);
    }
}
