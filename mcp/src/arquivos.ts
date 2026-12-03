import { readdir, readFile, realpath, stat } from "node:fs/promises";
import { extname, isAbsolute, join, relative, resolve, sep } from "node:path";
import { ErroGestor } from "./erros.js";

const MB = 1024 * 1024;

/** Limite por extensão; o do OFX é o mesmo que o servidor aceita. */
const LIMITES: Record<string, number> = {
  ".ofx": 5 * MB,
  ".qfx": 5 * MB,
  ".csv": 10 * MB,
  ".pdf": 10 * MB,
  ".xlsx": 10 * MB,
  ".png": 10 * MB,
  ".jpg": 10 * MB,
};

const PROFUNDIDADE = 3;
export const CARACTERES_POR_PARTE = 20_000;

export type Documento = { arquivo: string; tamanho: number; modificado_em: string };

function dentro(raiz: string, alvo: string): boolean {
  const caminho = relative(raiz, alvo);

  return caminho !== "" && caminho !== ".." && !caminho.startsWith(".." + sep) && !isAbsolute(caminho);
}

/** Caminho real de um arquivo permitido. Link simbólico que sai da pasta é recusado. */
export async function resolverArquivo(pasta: string, nome: string): Promise<{ caminho: string; extensao: string }> {
  const raiz = await realpath(pasta).catch(() => {
    throw new ErroGestor("CONFIGURACAO", "A pasta de GESTOR_PASTA_DOCUMENTOS não existe.");
  });
  const caminho = await realpath(resolve(raiz, nome)).catch(() => {
    throw new ErroGestor("ARQUIVO_NAO_ENCONTRADO", "Arquivo não encontrado na pasta autorizada.");
  });

  if (!dentro(raiz, caminho)) {
    throw new ErroGestor("FORA_DA_PASTA", "Só é permitido ler arquivos dentro da pasta autorizada.");
  }

  const extensao = extname(caminho).toLowerCase();
  const limite = LIMITES[extensao];

  if (!limite) {
    throw new ErroGestor("TIPO_NAO_PERMITIDO", `Tipos aceitos: ${Object.keys(LIMITES).join(", ")}.`);
  }

  const info = await stat(caminho);

  if (!info.isFile()) throw new ErroGestor("ARQUIVO_NAO_ENCONTRADO", "O caminho não é um arquivo.");
  if (info.size > limite) throw new ErroGestor("ARQUIVO_GRANDE", `O arquivo passa de ${limite / MB} MB.`);

  return { caminho, extensao };
}

export async function listarDocumentos(pasta: string): Promise<Documento[]> {
  const documentos: Documento[] = [];

  async function percorrer(diretorio: string, nivel: number): Promise<void> {
    for (const entrada of await readdir(diretorio, { withFileTypes: true })) {
      if (entrada.name.startsWith(".")) continue;

      const caminho = join(diretorio, entrada.name);

      // Links simbólicos não são listados: isDirectory e isFile são falsos para eles.
      if (entrada.isDirectory() && nivel < PROFUNDIDADE) {
        await percorrer(caminho, nivel + 1);
      } else if (entrada.isFile() && LIMITES[extname(entrada.name).toLowerCase()]) {
        const info = await stat(caminho);
        documentos.push({ arquivo: relative(pasta, caminho), tamanho: info.size, modificado_em: info.mtime.toISOString() });
      }
    }
  }

  await percorrer(pasta, 1).catch(() => {
    throw new ErroGestor("CONFIGURACAO", "Não foi possível ler a pasta de GESTOR_PASTA_DOCUMENTOS.");
  });

  return documentos.sort((a, b) => b.modificado_em.localeCompare(a.modificado_em)).slice(0, 200);
}

function decodificar(bytes: Buffer): string {
  try {
    return new TextDecoder("utf-8", { fatal: true }).decode(bytes);
  } catch {
    // Bancos brasileiros costumam exportar em Windows-1252.
    return new TextDecoder("windows-1252").decode(bytes);
  }
}

function celula(valor: unknown): string {
  if (valor === null || valor === undefined) return "";
  if (valor instanceof Date) return valor.toISOString().slice(0, 10);

  // 12 dígitos significativos tiram o resíduo de ponto flutuante das somas (4514.500000000001).
  if (typeof valor === "number") return String(Number(valor.toPrecision(12)));

  return String(valor).replace(/\s*\r?\n\s*/g, " ");
}

function escreverLinha(linha: unknown[]): string {
  const celulas = linha.map(celula);

  return celulas.some(Boolean) ? celulas.join(" | ") : "";
}

/** Uma "página" por planilha; o número da linha é o mesmo que aparece no Excel. */
async function lerPlanilhas(bytes: Buffer): Promise<{ titulo: string; linhas: string[] }[]> {
  const { default: lerXlsx } = await import("read-excel-file/node");
  const planilhas = await lerXlsx(bytes).catch(() => {
    throw new ErroGestor("ARQUIVO_INVALIDO", "Não foi possível ler a planilha. Confirme se é um .xlsx válido.");
  });

  return planilhas.map(({ sheet, data }) => ({ titulo: `planilha ${sheet}`, linhas: data.map(escreverLinha) }));
}

/** Texto numerado por linha (e por página no PDF, ou por planilha no XLSX) para o agente citar a origem de cada item. */
export async function lerDocumento(pasta: string, nome: string, parte = 1) {
  const { caminho, extensao } = await resolverArquivo(pasta, nome);

  if (extensao === ".png" || extensao === ".jpg") {
    throw new ErroGestor("SEM_TEXTO", "Imagem não tem texto para extrair. Peça ao usuário para anexar a imagem na conversa.");
  }

  const bytes = await readFile(caminho);
  let paginas: { titulo?: string; linhas: string[] }[];

  if (extensao === ".pdf") {
    const { extractText } = await import("unpdf");
    const textos = (await extractText(new Uint8Array(bytes), { mergePages: false })).text;

    if (textos.every((pagina) => !pagina.trim())) {
      throw new ErroGestor("SEM_TEXTO", "PDF digitalizado, sem texto. Peça ao usuário para anexar o arquivo na conversa.");
    }

    paginas = textos.map((pagina, p) => ({ titulo: `página ${p + 1}`, linhas: pagina.split(/\r?\n/) }));
  } else if (extensao === ".xlsx") {
    paginas = await lerPlanilhas(bytes);
  } else {
    paginas = [{ linhas: decodificar(bytes).split(/\r?\n/) }];
  }

  const texto = paginas
    .map(({ titulo, linhas }) => (titulo ? `--- ${titulo} ---\n` : "") + linhas.map((linha, i) => `${i + 1}: ${linha}`).join("\n"))
    .join("\n");

  const partes = Math.max(1, Math.ceil(texto.length / CARACTERES_POR_PARTE));

  if (parte > partes) throw new ErroGestor("PARTE_INVALIDA", `O documento tem ${partes} parte(s).`);

  return { arquivo: nome, parte, partes, texto: texto.slice((parte - 1) * CARACTERES_POR_PARTE, parte * CARACTERES_POR_PARTE) };
}
