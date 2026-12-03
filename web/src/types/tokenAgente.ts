export type TokenAgente = {
  id: number;
  nome: string;
  pode_efetivar: boolean;
  criado_em: string;
  ultimo_uso_em: string | null;
  expira_em: string | null;
};

/** Aplicativo remoto (claude.ai, ChatGPT) autorizado pelo login OAuth. */
export type ConexaoAgente = {
  id: number;
  nome: string;
  pode_efetivar: boolean;
  criado_em: string;
  ultimo_uso_em: string | null;
};

export type ConexoesAgente = {
  ativo: boolean;
  endereco: string | null;
  data: ConexaoAgente[];
};
