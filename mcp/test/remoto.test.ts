import { readFile, writeFile, mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { Client } from "@modelcontextprotocol/client";
import { InMemoryTransport } from "@modelcontextprotocol/server";
import { describe, expect, it } from "vitest";
import type { ApiGestor } from "../src/api.js";
import { criarServidor } from "../src/servidor.js";

// O servidor remoto (Laravel) publica as mesmas ferramentas a partir deste arquivo. Atualize com: npm run exportar
const ARQUIVO = join(dirname(fileURLToPath(import.meta.url)), "../../backend/resources/mcp/ferramentas.json");

async function exportar() {
  const [doCliente, doServidor] = InMemoryTransport.createLinkedPair();
  await criarServidor({} as ApiGestor, null).connect(doServidor);
  const cliente = new Client({ name: "exportar", version: "0" });
  await cliente.connect(doCliente);
  const { tools } = await cliente.listTools();
  const instrucoes = cliente.getInstructions();
  await cliente.close();

  return {
    instrucoes,
    ferramentas: tools.map(({ name, description, inputSchema, annotations }) => ({ name, description, inputSchema, annotations })),
  };
}

describe("ferramentas do acesso remoto", () => {
  it("não expõe nada que leia arquivos", async () => {
    const { ferramentas } = await exportar();
    const nomes = ferramentas.map((f) => f.name);

    expect(nomes).toHaveLength(12);
    expect(nomes).toContain("gestor_analisar_ofx");
    expect(nomes).not.toContain("gestor_ler_documento");
    expect(nomes).not.toContain("gestor_listar_documentos");
    expect(nomes).not.toContain("gestor_importar_ofx");
    expect(JSON.stringify(ferramentas.map((f) => f.inputSchema))).not.toContain('"arquivo"');
  });

  it("o arquivo lido pelo servidor remoto está em dia", async () => {
    const atual = `${JSON.stringify(await exportar(), null, 2)}\n`;

    if (process.env.ATUALIZAR) {
      await mkdir(dirname(ARQUIVO), { recursive: true });
      await writeFile(ARQUIVO, atual);
    }

    expect(await readFile(ARQUIVO, "utf8")).toBe(atual);
  });
});
