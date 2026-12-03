/** Erro com código estável, para o agente saber o próximo passo. */
export class ErroGestor extends Error {
  constructor(
    readonly codigo: string,
    mensagem: string,
    readonly dados: Record<string, unknown> = {},
  ) {
    super(mensagem);
  }
}
