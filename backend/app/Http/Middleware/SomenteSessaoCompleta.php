<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * O Sanctum só confere habilidades onde alguém pergunta. Aqui a pergunta é feita para o grupo
 * inteiro: passam a sessão da web e o token irrestrito (`*`) do login; qualquer token limitado,
 * como o de um agente, é barrado.
 */
class SomenteSessaoCompleta
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken && !$token->can('*')) {
            return response()->json(['message' => 'Este token de acesso não permite esta operação.'], 403);
        }

        return $next($request);
    }
}
