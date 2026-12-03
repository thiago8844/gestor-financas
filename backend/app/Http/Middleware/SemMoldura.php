<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Login e autorização não podem ser embutidos em outra página (clickjacking) nem ficar em cache. */
class SemMoldura
{
    public function handle(Request $request, Closure $next): Response
    {
        $resposta = $next($request);
        $resposta->headers->set('X-Frame-Options', 'DENY');
        $resposta->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $resposta->headers->set('Referrer-Policy', 'no-referrer');
        $resposta->headers->set('Cache-Control', 'no-store, private');

        return $resposta;
    }
}
