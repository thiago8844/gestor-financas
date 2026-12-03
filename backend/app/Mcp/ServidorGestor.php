<?php

namespace App\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Contracts\Transport;

/**
 * Servidor MCP remoto. Instruções e ferramentas vêm de resources/mcp/ferramentas.json, gerado
 * pela ponte local (cd mcp && npm run exportar) para as duas nunca divergirem.
 */
class ServidorGestor extends Server
{
    protected string $name = 'gestor-financas';

    protected string $version = '0.1.0';

    public int $defaultPaginationLength = 50;

    protected array $capabilities = [self::CAPABILITY_TOOLS => ['listChanged' => false]];

    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        $definicao = json_decode(file_get_contents(resource_path('mcp/ferramentas.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->instructions = $definicao['instrucoes'];
        $this->tools = array_map(fn (array $ferramenta) => new FerramentaRemota($ferramenta), $definicao['ferramentas']);
    }
}
