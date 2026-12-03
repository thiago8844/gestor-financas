#!/usr/bin/env node
import { StdioServerTransport } from "@modelcontextprotocol/server/stdio";
import { ApiGestor } from "./api.js";
import { carregarConfig } from "./config.js";
import { ErroGestor } from "./erros.js";
import { criarServidor } from "./servidor.js";

// stdout é do protocolo: qualquer mensagem nossa vai para stderr.
try {
  const config = await carregarConfig(process.env);
  await criarServidor(new ApiGestor(config.apiUrl, config.token), config.pastaDocumentos).connect(new StdioServerTransport());
} catch (erro) {
  console.error(erro instanceof ErroGestor ? erro.message : erro);
  process.exit(1);
}
