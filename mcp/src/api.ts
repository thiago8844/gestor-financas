import { ErroGestor } from "./erros.js";

type Opcoes = {
  consulta?: Record<string, string | number | undefined>;
  json?: unknown;
  form?: FormData;
};

const CODIGOS: Record<number, [string, string]> = {
  401: ["TOKEN_INVALIDO", "Token inválido, vencido ou revogado. Gere outro em Configurações > Acesso de agentes."],
  403: ["SEM_PERMISSAO", "Este token não permite a operação."],
  404: ["NAO_ENCONTRADO", "Recurso não encontrado."],
  429: ["MUITOS_PEDIDOS", "Muitos pedidos em pouco tempo. Aguarde um minuto."],
};

export class ApiGestor {
  constructor(
    private readonly base: string,
    private readonly token: string,
    private readonly buscar: typeof fetch = fetch,
  ) {}

  async pedir(metodo: string, caminho: string, opcoes: Opcoes = {}): Promise<Record<string, unknown>> {
    const url = new URL(this.base + caminho);

    for (const [chave, valor] of Object.entries(opcoes.consulta ?? {})) {
      if (valor !== undefined) url.searchParams.set(chave, String(valor));
    }

    const headers: Record<string, string> = { Accept: "application/json", Authorization: `Bearer ${this.token}` };
    if (opcoes.json !== undefined) headers["Content-Type"] = "application/json";

    let resposta: Response;

    try {
      resposta = await this.buscar(url, {
        method: metodo,
        headers,
        body: opcoes.form ?? (opcoes.json !== undefined ? JSON.stringify(opcoes.json) : undefined),
        // Redirecionamento levaria o token para outro endereço.
        redirect: "error",
        signal: AbortSignal.timeout(60_000),
      });
    } catch {
      throw new ErroGestor(
        "SEM_CONEXAO",
        "Não foi possível falar com o Gestor. Confira GESTOR_API_URL e se o servidor está no ar. Se era uma efetivação, repita o mesmo pedido: não grava duas vezes.",
      );
    }

    const corpo = (await resposta.json().catch(() => null)) as Record<string, unknown> | null;

    if (resposta.ok && corpo) return corpo;

    const { codigo, message, errors, ...dados } = corpo ?? {};

    if (typeof codigo === "string") {
      throw new ErroGestor(codigo, String(message ?? "Pedido recusado."), dados);
    }

    if (resposta.status === 422) {
      throw new ErroGestor("DADOS_INVALIDOS", String(message ?? "Dados inválidos."), { erros: errors });
    }

    const [padrao, texto] = CODIGOS[resposta.status] ?? ["ERRO_SERVIDOR", `O Gestor respondeu ${resposta.status}.`];
    throw new ErroGestor(padrao, texto);
  }
}
