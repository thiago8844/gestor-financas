<?php

namespace App\Http\Controllers\Agente;

use App\Actions\CriarCategoriaTransacao;
use App\Http\Controllers\Controller;
use App\Models\Categoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CategoriaController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $dados = $request->validate(['nome' => ['required', 'string', 'max:255']]);
        $userId = $request->user()->id;
        // Mesma convenção da tela de categorias: nome em maiúsculas.
        $nome = trim(mb_strtoupper($dados['nome']));

        $existente = Categoria::where('user_id', $userId)->get()
            ->first(fn (Categoria $c) => mb_strtoupper(trim($c->name)) === $nome);

        $categoria = $existente ?? CriarCategoriaTransacao::executar($userId, $nome);

        return response()->json(
            ['id' => $categoria->id, 'nome' => $categoria->name, 'ja_existia' => $existente !== null],
            $existente ? 200 : 201
        );
    }
}
