<?php

namespace App\Http\Controllers;

use App\Actions\Mcp\RevogarConexao;
use App\Models\ConexaoAgente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Aplicativos remotos, pela tela. Fica no grupo de sessão completa: agente não se autoriza. */
class ConexaoAgenteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $conexoes = ConexaoAgente::where('user_id', $request->user()->id)->latest('id')->get();

        return response()->json([
            'ativo' => config('mcp_remoto.ativo'),
            'endereco' => config('mcp_remoto.ativo') ? url('/mcp') : null,
            'data' => $conexoes->map(fn (ConexaoAgente $conexao) => $this->montar($conexao)),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $dados = $request->validate(['pode_efetivar' => ['required', 'boolean']]);
        $conexao = $this->doUsuario($request, $id);
        $conexao->update(['pode_efetivar' => (bool) $dados['pode_efetivar']]);

        return response()->json(['data' => $this->montar($conexao)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        RevogarConexao::executar($this->doUsuario($request, $id));

        return response()->json(['message' => 'Acesso revogado.']);
    }

    private function doUsuario(Request $request, int $id): ConexaoAgente
    {
        return ConexaoAgente::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function montar(ConexaoAgente $conexao): array
    {
        return [
            'id' => $conexao->id,
            'nome' => $conexao->client_name,
            'pode_efetivar' => $conexao->pode_efetivar,
            'criado_em' => $conexao->created_at,
            'ultimo_uso_em' => $conexao->last_used_at,
        ];
    }
}
