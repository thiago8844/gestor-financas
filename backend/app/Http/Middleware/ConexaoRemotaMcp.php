<?php

namespace App\Http\Middleware;

use App\Models\ConexaoAgente;
use Closure;
use Illuminate\Http\Request;
use Laravel\Mcp\Server\Registrar;
use Symfony\Component\HttpFoundation\Response;

/** Liga o token OAuth à conexão do usuário, que guarda o que aquele aplicativo pode fazer. */
class ConexaoRemotaMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user('mcp');
        $token = $usuario->currentAccessToken();

        if (!$token || !$usuario->tokenCan(Registrar::OAUTH_SCOPE)) {
            return response()->json(['message' => 'Este acesso não permite usar o MCP.'], 403);
        }

        $conexao = ConexaoAgente::paraCliente((int) $usuario->getKey(), (string) $token->oauth_client_id);
        $conexao->forceFill(['last_used_at' => now()])->save();
        $request->attributes->set('conexao_mcp', $conexao);

        return $next($request);
    }
}
