<?php

return [
    /*
     * Acesso remoto (claude.ai web e celular, ChatGPT): servidor MCP em /mcp com login OAuth.
     * Desligado, nenhuma dessas rotas existe. Ver docs/manual-usuario.md antes de ligar.
     */
    'ativo' => (bool) env('MCP_REMOTO_ATIVO', false),
];
