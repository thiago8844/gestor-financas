<?php

namespace App\Http\Controllers;

use App\Support\Agente\Habilidades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** Gestão dos tokens de agente pela tela. Fica no grupo de sessão completa: agente não cria token. */
class TokenAgenteController extends Controller
{
    public const VALIDADE_PADRAO_DIAS = 90;

    public function index(Request $request): JsonResponse
    {
        $tokens = $request->user()->tokens()->latest('id')->get()
            ->filter(fn (PersonalAccessToken $token) => $this->ehDeAgente($token))
            ->map(fn (PersonalAccessToken $token) => $this->montar($token))
            ->values();

        return response()->json(['data' => $tokens]);
    }

    public function store(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'nome' => ['required', 'string', 'max:60'],
            'pode_efetivar' => ['required', 'boolean'],
            'validade_dias' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $token = $request->user()->createToken(
            $dados['nome'],
            Habilidades::paraNovoToken($request->boolean('pode_efetivar')),
            now()->addDays((int) ($dados['validade_dias'] ?? self::VALIDADE_PADRAO_DIAS)),
        );

        // O valor em texto só existe nesta resposta; o banco guarda o hash.
        return response()->json([
            'data' => $this->montar($token->accessToken),
            'token' => $token->plainTextToken,
        ], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $token = $request->user()->tokens()->find($id);

        if (!$token || !$this->ehDeAgente($token)) {
            return response()->json(['message' => 'Token não encontrado.'], 404);
        }

        $token->delete();

        return response()->json(['message' => 'Acesso revogado.']);
    }

    private function ehDeAgente(PersonalAccessToken $token): bool
    {
        return in_array(Habilidades::LER, $token->abilities ?? [], true);
    }

    private function montar(PersonalAccessToken $token): array
    {
        return [
            'id' => $token->id,
            'nome' => $token->name,
            'pode_efetivar' => in_array(Habilidades::EFETIVAR, $token->abilities ?? [], true),
            'criado_em' => $token->created_at,
            'ultimo_uso_em' => $token->last_used_at,
            'expira_em' => $token->expires_at,
        ];
    }
}
