import { readFile, stat } from "node:fs/promises";
import { ErroGestor } from "./erros.js";

export type Config = {
  apiUrl: string;
  token: string;
  pastaDocumentos: string;
};

const LOCAIS = new Set(["localhost", "127.0.0.1", "[::1]"]);

export function validarUrl(valor: string): string {
  let url: URL;

  try {
    url = new URL(valor);
  } catch {
    throw new ErroGestor("CONFIGURACAO", "GESTOR_API_URL não é um endereço válido.");
  }

  if (url.protocol !== "https:" && !(url.protocol === "http:" && LOCAIS.has(url.hostname))) {
    throw new ErroGestor("CONFIGURACAO", "GESTOR_API_URL precisa usar HTTPS (HTTP só em localhost).");
  }

  return url.toString().replace(/\/+$/, "");
}

export async function lerToken(caminho: string): Promise<string> {
  const info = await stat(caminho).catch(() => null);

  if (!info?.isFile()) {
    throw new ErroGestor("CONFIGURACAO", "O arquivo de GESTOR_TOKEN_ARQUIVO não existe.");
  }

  if (process.platform !== "win32" && (info.mode & 0o077) !== 0) {
    throw new ErroGestor("CONFIGURACAO", "O arquivo do token está legível por outros usuários. Rode: chmod 600 no arquivo.");
  }

  const token = (await readFile(caminho, "utf8")).trim();

  if (!token) {
    throw new ErroGestor("CONFIGURACAO", "O arquivo do token está vazio.");
  }

  return token;
}

export async function carregarConfig(env: NodeJS.ProcessEnv): Promise<Config> {
  for (const nome of ["GESTOR_API_URL", "GESTOR_TOKEN_ARQUIVO", "GESTOR_PASTA_DOCUMENTOS"]) {
    if (!env[nome]) {
      throw new ErroGestor("CONFIGURACAO", `Defina a variável ${nome}.`);
    }
  }

  return {
    apiUrl: validarUrl(env.GESTOR_API_URL!),
    token: await lerToken(env.GESTOR_TOKEN_ARQUIVO!),
    pastaDocumentos: env.GESTOR_PASTA_DOCUMENTOS!,
  };
}
