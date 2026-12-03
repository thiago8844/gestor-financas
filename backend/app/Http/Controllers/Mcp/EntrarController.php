<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Login usado só para autorizar um aplicativo remoto. Não dá acesso à API nem à tela. */
class EntrarController extends Controller
{
    public function formulario(): View
    {
        return view('mcp.entrar');
    }

    public function entrar(Request $request): RedirectResponse
    {
        $dados = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);

        if (!Auth::guard('mcp_web')->attempt($dados)) {
            throw ValidationException::withMessages(['email' => 'E-mail ou senha incorretos.']);
        }

        $request->session()->regenerate();

        // Só volta para um pedido de autorização; aberto direto, não há para onde ir.
        return redirect()->intended(route('mcp.entrar'));
    }
}
