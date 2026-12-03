<?php

namespace App\Support\Mcp;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;

/**
 * Chama a API de agente por dentro do próprio processo. Assim o acesso remoto passa pelas mesmas
 * rotas, habilidades, validações, limites e trilha de operações que a ponte local.
 */
final class ApiInterna
{
    private const PREFIXO = '/api/agente/v1';

    public static function pedir(
        User $usuario,
        AcessoRemoto $acesso,
        string $metodo,
        string $caminho,
        array $consulta = [],
        ?array $json = null,
    ): array {
        $pedido = Request::create(
            url(self::PREFIXO . $caminho),
            $metodo,
            $metodo === 'GET' ? array_filter($consulta, fn ($valor) => $valor !== null) : [],
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: $json === null ? null : json_encode((object) $json),
        );

        $anterior = app('request');
        $guardaAnterior = Auth::getDefaultDriver();

        try {
            self::usar($pedido);
            Auth::guard('sanctum')->setUser($usuario->withAccessToken($acesso));

            $resposta = (new Pipeline(app()))
                ->send($pedido)
                ->through([TrimStrings::class, ConvertEmptyStringsToNull::class])
                ->then(fn (Request $limpo) => Route::dispatch($limpo));
        } finally {
            Auth::guard('sanctum')->forgetUser();
            Auth::shouldUse($guardaAnterior);
            self::usar($anterior);
        }

        return [$resposta->getStatusCode(), json_decode((string) $resposta->getContent(), true)];
    }

    private static function usar(Request $pedido): void
    {
        app()->instance('request', $pedido);
        Facade::clearResolvedInstance('request');
    }
}
