import { chmod, mkdir, mkdtemp, rm, symlink, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { afterAll, beforeAll, describe, expect, it, vi } from "vitest";
import { ApiGestor } from "../src/api.js";
import { lerDocumento, listarDocumentos, resolverArquivo } from "../src/arquivos.js";
import { lerToken, validarUrl } from "../src/config.js";
import { executar, registrarFerramentas } from "../src/ferramentas.js";

/** Planilha mínima: cabeçalho, uma linha vazia e "Pão | 12.5". */
const PLANILHA =
  "UEsDBBQAAAAIAHojg11bma6u5QAAAAsCAAATAAAAW0NvbnRlbnRfVHlwZXNdLnhtbK2RvVLDMBCEX0WjNhOdk4KCsZ0i0AYKXuCQz7HG+hudEszbIzuBggnQUN1Iu3vfalTvJmfFmRKb4Bu5UZXctfXLeyQWRfHcyCHneA/AeiCHrEIkX5Q+JIe5HNMRIuoRjwTbqroDHXwmn9d53iHb+oF6PNksHqdyfaEksizF/mKcWY3EGK3RmIsOZ999o6yvBFWSi4cHE3lVDBJuEmblZ8A191SenUxH4hlTPqArLpgsvIU0voYwqt+X3GgZ+t5o6oI+uRJRHBNhxwNRdlYtUzk0fvU3fzEzLGPzz0W+9n/2gOW72w9QSwMEFAAAAAgAeiODXUuDozqWAAAABQEAAAsAAABfcmVscy8ucmVsc43PPQ7CMAwF4KtEPkDdMjCgpl1YuiIuEFL3R23iyAlQbk9GihgY/fz0Wa7bza3qQRJn9hqqooS2qS+0mpSDOM0hqtzwUcOUUjghRjuRM7HgQD5vBhZnUh5lxGDsYkbCQ1keUT4N2Juq6zVI11egrq9A/9g8DLOlM9u7I59+nPhqZNnISEnDtuKTZbkxL0VGAZsadw82b1BLAwQUAAAACAB6I4NdNk177KAAAAD5AAAADwAAAHhsL3dvcmtib29rLnhtbI2PSw6DMAxErxL5AAS66AKFsKkqcYwUTBNBPrJD2+M3grLvyp+R33hU//GreCGxi6GDpqqh1+odaXnEuIgiBu7A5pxaKXm06A1XMWEoyhzJm1xGekpOhGZii5j9Ki91fZXeuAAHoaV/GHGe3Yi3OG4eQz4ghKvJ5TW2LjFotTvwr4pgPHZwN3kjA2LfDVNJAYJaVxoapgakVvI8k2cy/QVQSwMEFAAAAAgAeiODXW026XSaAAAABgEAABoAAAB4bC9fcmVscy93b3JrYm9vay54bWwucmVsc43POw7CMAwG4KtEPkDdMjCgpl1YWBEXiFK3qdo8FJvX7YkYEJUYmCz/tj7Lbf/wq7pR5jkGDU1VQ9+1Z1qNlIDdnFiVjcAanEg6ILJ15A1XMVEokzFmb6S0ecJk7GImwl1d7zF/G7A11WnQkE9DA+ryTPSPHcdxtnSM9uopyI8TeI95YUckBTV5ItHwiRjfpamKCti1uPmwewFQSwMEFAAAAAgAeiODXR2w3IC/AAAAWAEAABgAAAB4bC93b3Jrc2hlZXRzL3NoZWV0MS54bWx1kE0OgjAQRq9CegCGn+jClBINBzAxcd9glUbakukEvI8LD8LFLMQQXLCb+SZvXmZ4+TJt1Cv02tmCpXHCSsEHh0/fKEVRmFpfsIaoOwD4ulFG+th1yobJ3aGRFFp8gO9QydsMmRayJNmDkdoyweeskiQFRzdEGCwhrafimLKICqZtq626EIZce8FJVMrXqMfP+HYcSHCYYqh/2GkLu8rW4T8AwbmI80Wcb2w4bxgnshdpFu849OvNsDoPlr+JL1BLAQIUAxQAAAAIAHojg11bma6u5QAAAAsCAAATAAAAAAAAAAAAAACAAQAAAABbQ29udGVudF9UeXBlc10ueG1sUEsBAhQDFAAAAAgAeiODXUuDozqWAAAABQEAAAsAAAAAAAAAAAAAAIABFgEAAF9yZWxzLy5yZWxzUEsBAhQDFAAAAAgAeiODXTZNe+ygAAAA+QAAAA8AAAAAAAAAAAAAAIAB1QEAAHhsL3dvcmtib29rLnhtbFBLAQIUAxQAAAAIAHojg11tNul0mgAAAAYBAAAaAAAAAAAAAAAAAACAAaICAAB4bC9fcmVscy93b3JrYm9vay54bWwucmVsc1BLAQIUAxQAAAAIAHojg10dsNyAvwAAAFgBAAAYAAAAAAAAAAAAAACAAXQDAAB4bC93b3Jrc2hlZXRzL3NoZWV0MS54bWxQSwUGAAAAAAUABQBFAQAAaQQAAAAA";

let raiz: string;
let pasta: string;

beforeAll(async () => {
  raiz = await mkdtemp(join(tmpdir(), "mcp-teste-"));
  pasta = join(raiz, "documentos");
  await mkdir(pasta);
  await writeFile(join(raiz, "segredo.csv"), "fora");
  await writeFile(join(pasta, "extrato.csv"), Buffer.from("data;descrição\n05/10;pão", "latin1"));
  await writeFile(join(pasta, "script.sh"), "x");
  await writeFile(join(pasta, "fatura.xlsx"), Buffer.from(PLANILHA, "base64"));
  await writeFile(join(pasta, "falsa.xlsx"), "não é planilha");
  await symlink(join(raiz, "segredo.csv"), join(pasta, "atalho.csv"));
});

afterAll(() => rm(raiz, { recursive: true, force: true }));

describe("pasta autorizada", () => {
  it.each(["../segredo.csv", "atalho.csv"])("recusa %s, que sai da pasta", async (nome) => {
    await expect(resolverArquivo(pasta, nome)).rejects.toMatchObject({ codigo: "FORA_DA_PASTA" });
  });

  it("recusa caminho absoluto de fora e extensão não permitida", async () => {
    await expect(resolverArquivo(pasta, join(raiz, "segredo.csv"))).rejects.toMatchObject({ codigo: "FORA_DA_PASTA" });
    await expect(resolverArquivo(pasta, "script.sh")).rejects.toMatchObject({ codigo: "TIPO_NAO_PERMITIDO" });
  });

  it("lista só arquivos aceitos e sem links", async () => {
    expect((await listarDocumentos(pasta)).map((d) => d.arquivo).sort()).toEqual(["extrato.csv", "falsa.xlsx", "fatura.xlsx"]);
  });

  it("lê texto em Windows-1252 com número de linha", async () => {
    expect((await lerDocumento(pasta, "extrato.csv")).texto).toBe("1: data;descrição\n2: 05/10;pão");
  });
});

describe("planilha", () => {
  it("lê o XLSX mantendo o número da linha do Excel", async () => {
    expect((await lerDocumento(pasta, "fatura.xlsx")).texto).toBe("--- planilha Fatura ---\n1: Descrição | Valor\n2: \n3: Pão | 12.5");
  });

  it("recusa arquivo que não é planilha", async () => {
    await expect(lerDocumento(pasta, "falsa.xlsx")).rejects.toMatchObject({ codigo: "ARQUIVO_INVALIDO" });
  });
});

describe("configuração", () => {
  it("exige HTTPS fora do computador local", () => {
    expect(() => validarUrl("http://exemplo.com/api/agente/v1")).toThrow(/HTTPS/);
    expect(validarUrl("http://127.0.0.1:8000/api/agente/v1/")).toBe("http://127.0.0.1:8000/api/agente/v1");
  });

  it.skipIf(process.platform === "win32")("recusa token legível por outros usuários", async () => {
    const caminho = join(raiz, "token");
    await writeFile(caminho, "abc\n");
    await chmod(caminho, 0o644);
    await expect(lerToken(caminho)).rejects.toMatchObject({ codigo: "CONFIGURACAO" });
    await chmod(caminho, 0o600);
    await expect(lerToken(caminho)).resolves.toBe("abc");
  });
});

describe("API", () => {
  const responder = (status: number, corpo: unknown) =>
    vi.fn(async () => new Response(JSON.stringify(corpo), { status })) as unknown as typeof fetch;

  it("repassa o código estável do servidor", async () => {
    const api = new ApiGestor("https://x.test", "t", responder(409, { codigo: "VERSAO_ANTIGA", message: "Mudou", versao: 3 }));
    await expect(api.pedir("GET", "/ofx")).rejects.toMatchObject({ codigo: "VERSAO_ANTIGA", dados: { versao: 3 } });
  });

  it.each([[401, "TOKEN_INVALIDO"], [403, "SEM_PERMISSAO"], [500, "ERRO_SERVIDOR"]])("mapeia %i", async (status, codigo) => {
    const api = new ApiGestor("https://x.test", "t", responder(status, { message: "x" }));
    await expect(api.pedir("GET", "/ofx")).rejects.toMatchObject({ codigo });
  });

  it("não segue redirecionamento e não vaza o token em erros nem no log", async () => {
    const log = vi.spyOn(console, "error").mockImplementation(() => {});
    const buscar = vi.fn(async (_url: unknown, init?: RequestInit) => {
      expect(init?.redirect).toBe("error");
      throw new Error("falha com Bearer segredo-123");
    }) as unknown as typeof fetch;

    const resultado = await executar(() => new ApiGestor("https://x.test", "segredo-123", buscar).pedir("GET", "/ofx"));

    expect(resultado.isError).toBe(true);
    expect(JSON.stringify([resultado, log.mock.calls])).not.toContain("segredo-123");
    log.mockRestore();
  });
});

describe("lotes", () => {
  type Resposta = { isError?: boolean; content: { text: string }[] };

  function ferramentas() {
    const chamadas: [string, string, unknown?][] = [];
    const api = {
      pedir: async (metodo: string, caminho: string, opcoes?: unknown) => {
        chamadas.push([metodo, caminho, opcoes]);
        return { data: { id: 7 } };
      },
    } as unknown as ApiGestor;
    const mapa = new Map<string, { chamar: (args: unknown) => Promise<Resposta>; destrutiva: boolean }>();
    const server = {
      registerTool: (nome: string, config: { annotations: { destructiveHint: boolean } }, chamar: (args: unknown) => Promise<Resposta>) =>
        mapa.set(nome, { chamar, destrutiva: config.annotations.destructiveHint }),
    };
    registrarFerramentas(server as unknown as Parameters<typeof registrarFerramentas>[0], api, pasta);

    return { chamadas, mapa };
  }

  it("marca como destrutivas só efetivar e desfazer", () => {
    const destrutivas = [...ferramentas().mapa].filter(([, f]) => f.destrutiva).map(([nome]) => nome);
    expect(destrutivas).toEqual(["gestor_efetivar", "gestor_desfazer"]);
  });

  it("envia o documento de origem antes de abrir o lote", async () => {
    const { chamadas, mapa } = ferramentas();
    await mapa.get("gestor_abrir_lote")!.chamar({ ref_cliente: "r1", arquivo: "extrato.csv" });

    expect(chamadas.map((c) => c[1])).toEqual(["/documentos", "/lotes"]);
    expect(chamadas[1][2]).toEqual({ json: { ref_cliente: "r1", documento_id: 7 } });
  });

  it("leva cada alvo à sua rota e exige a chave certa do item", async () => {
    const { chamadas, mapa } = ferramentas();
    const salvar = mapa.get("gestor_salvar_itens")!;

    await salvar.chamar({ alvo: "lote:3", versao: 1, itens: [{ ref: "a" }] });
    await salvar.chamar({ alvo: "ofx:4", versao: 1, itens: [{ id: 9 }] });
    const recusado = await salvar.chamar({ alvo: "lote:3", versao: 1, itens: [{ id: 9 }] });

    expect(chamadas.map(([metodo, caminho]) => `${metodo} ${caminho}`)).toEqual(["PUT /lotes/3/itens", "PATCH /ofx/4/itens"]);
    expect(recusado.isError).toBe(true);
  });

  it("abre lote de fatura só com cartão, mês e total juntos", async () => {
    const { chamadas, mapa } = ferramentas();
    const abrir = mapa.get("gestor_abrir_lote")!;
    const fatura = { ref_cliente: "f1", tipo: "FATURA", cartao_id: 2, mes_referencia: "2026-11", total_informado_centavos: 100 };

    await abrir.chamar(fatura);
    const semTotal = await abrir.chamar({ ...fatura, total_informado_centavos: undefined });
    const avulsoComCartao = await abrir.chamar({ ref_cliente: "a1", cartao_id: 2 });

    expect(chamadas).toEqual([["POST", "/lotes", { json: fatura }]]);
    expect([semTotal.isError, avulsoComCartao.isError]).toEqual([true, true]);
  });

  it("grava total ou justificativa sem itens, só em lote", async () => {
    const { chamadas, mapa } = ferramentas();
    const salvar = mapa.get("gestor_salvar_itens")!;

    await salvar.chamar({ alvo: "lote:3", versao: 2, justificativa: "tarifa em disputa" });
    const noExtrato = await salvar.chamar({ alvo: "ofx:3", versao: 2, justificativa: "x" });
    const vazio = await salvar.chamar({ alvo: "lote:3", versao: 2 });

    expect(chamadas).toEqual([["PUT", "/lotes/3/itens", { json: { versao: 2, itens: undefined, justificativa: "tarifa em disputa" } }]]);
    expect([noExtrato.isError, vazio.isError]).toEqual([true, true]);
  });

  it("lê recorrências e empréstimos e simula sem passar por rascunho", async () => {
    const { chamadas, mapa } = ferramentas();

    await mapa.get("gestor_ver_recorrencias")!.chamar({ ativa: false });
    await mapa.get("gestor_ver_recorrencias")!.chamar({ recorrencia_id: 3, busca: "net" });
    await mapa.get("gestor_ver_emprestimos")!.chamar({ emprestimo_id: 4 });
    await mapa.get("gestor_simular_emprestimo")!.chamar({ valor_centavos: 100 });

    expect(chamadas).toEqual([
      ["GET", "/recorrencias", { consulta: { ativa: 0, natureza: undefined } }],
      ["GET", "/recorrencias/3", { consulta: { busca: "net" } }],
      ["GET", "/emprestimos/4", undefined],
      ["POST", "/emprestimos/simular", { json: { valor_centavos: 100 } }],
    ]);
  });

  it("abre a conciliação com o extrato ou a retoma, nunca os dois", async () => {
    const { chamadas, mapa } = ferramentas();
    const iniciar = mapa.get("gestor_iniciar_conciliacao")!;

    await iniciar.chamar({ conciliacao_id: 5 });
    const nenhum = await iniciar.chamar({});
    const errado = await iniciar.chamar({ arquivo: "extrato.csv" });

    expect(chamadas).toEqual([["POST", "/conciliacoes", { json: { conciliacao_id: 5 } }]]);
    expect([nenhum.isError, errado.isError]).toEqual([true, true]);
  });
});
