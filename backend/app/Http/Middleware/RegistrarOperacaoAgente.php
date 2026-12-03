<?php

namespace App\Http\Middleware;

use App\Models\OperacaoAgente;
use App\Support\Mcp\AcessoRemoto;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class RegistrarOperacaoAgente
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($user = $request->user()) {
            $acesso = $user->currentAccessToken();
            $token = $acesso instanceof PersonalAccessToken ? $acesso : null;

            OperacaoAgente::create([
                'user_id' => $user->id,
                'token_id' => $token?->id,
                'token_name' => $acesso instanceof AcessoRemoto ? $acesso->nome() : $token?->name,
                'operation' => $request->route()?->getName() ?? $request->method(),
                'target' => $request->route('id'),
                'http_status' => $response->getStatusCode(),
                'counts' => $request->attributes->get('contagens_agente'),
            ]);
        }

        return $response;
    }
}
