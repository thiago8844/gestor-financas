<?php

namespace App\Mcp;

use App\Models\ConexaoAgente;
use App\Models\User;
use App\Support\Mcp\AcessoRemoto;
use App\Support\Mcp\ErroRemoto;
use App\Support\Mcp\OperacoesRemotas;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

class FerramentaRemota extends Tool
{
    public function __construct(private readonly array $definicao) {}

    public function name(): string
    {
        return $this->definicao['name'];
    }

    public function description(): string
    {
        return $this->definicao['description'];
    }

    public function toArray(): array
    {
        $esquema = $this->definicao['inputSchema'];

        if (empty($esquema['properties'])) {
            $esquema['properties'] = (object) [];
        }

        return [
            'name' => $this->name(),
            'description' => $this->description(),
            'inputSchema' => $esquema,
            'annotations' => $this->definicao['annotations'],
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        /** @var ConexaoAgente $conexao */
        $conexao = request()->attributes->get('conexao_mcp');
        // Só os campos que a ferramenta declara chegam à API.
        $args = array_intersect_key($request->all(), (array) ($this->definicao['inputSchema']['properties'] ?? []));

        try {
            $operacoes = new OperacoesRemotas(User::findOrFail($conexao->user_id), new AcessoRemoto($conexao));

            return Response::structured($operacoes->executar($this->name(), $args));
        } catch (ErroRemoto $erro) {
            return Response::error(json_encode($erro->paraAgente(), JSON_UNESCAPED_UNICODE));
        } catch (Throwable $erro) {
            report($erro);

            return Response::error(json_encode(['codigo' => 'ERRO_INTERNO', 'mensagem' => 'Falha inesperada no Gestor.']));
        }
    }
}
