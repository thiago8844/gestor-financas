export type LoteStatus = "RASCUNHO" | "EFETIVADO" | "DESFEITO" | "DESCARTADO";

export type LoteAcaoAvulsa = "DESPESA" | "RECEITA" | "TRANSFERENCIA" | "DESPESA_CARTAO";

export type LoteAcaoFatura =
  | "COMPRA"
  | "PARCELA"
  | "ESTORNO"
  | "JUROS"
  | "IOF"
  | "ENCARGO"
  | "ANUIDADE"
  | "SALDO_ANTERIOR"
  | "PAGAMENTO"
  | "PREENCHER_VALOR";

export type LoteAcaoConciliacao =
  | "VINCULAR"
  | "LANCAR"
  | "TRANSFERIR"
  | "PAGAR_FATURA"
  | "ADIAR"
  | "IGNORAR_LINHA"
  | "MANTER_SO_APP"
  | "VOLTAR_PENDENTE";

export type LoteAcaoContrato =
  | "CRIAR_RECORRENCIA"
  | "EDITAR_RECORRENCIA"
  | "PAUSAR_RECORRENCIA"
  | "REATIVAR_RECORRENCIA"
  | "VINCULAR_RECORRENCIA"
  | "LANCAR_RECORRENCIA"
  | "CRIAR_EMPRESTIMO"
  | "EDITAR_EMPRESTIMO"
  | "REFAZER_EMPRESTIMO"
  | "BAIXAR_PARCELA"
  | "REVERTER_BAIXA"
  | "PARCELA_NAO_PAGA"
  | "AMORTIZAR"
  | "AUMENTAR"
  | "ENCERRAR_EMPRESTIMO"
  | "CANCELAR_EMPRESTIMO";

export type LoteAcao = LoteAcaoAvulsa | LoteAcaoFatura | LoteAcaoConciliacao | LoteAcaoContrato;

export type Lote = {
  id: number;
  ref_cliente: string;
  titulo: string | null;
  tipo: "AVULSO" | "FATURA" | "CONCILIACAO" | "CONTRATOS";
  /** Só em lote de fatura. */
  cartao_id?: number;
  cartao?: string | null;
  mes_referencia?: string;
  /** Só em lote de conciliação. */
  conciliacao_id?: number | null;
  conta?: string | null;
  finalizar?: boolean;
  total_informado_centavos?: number;
  justificativa?: string | null;
  status: LoteStatus;
  versao: number;
  documento: { id: number; nome: string } | null;
  itens: number;
  selecionados: number;
  para_revisar: number;
  criado_em: string;
};

export type LoteCandidato = { id: number | null; data: string; valor_centavos: number; descricao: string };

export type LoteItem = {
  id: number;
  ref: string;
  acao: LoteAcao;
  descricao: string;
  /** Nulo só em contratos: recorrência sem valor ou ação sem valor. */
  valor_centavos: number | null;
  data: string;
  conta_id: number | null;
  cartao_id: number | null;
  conta_destino_id: number | null;
  category_id: number | null;
  budget_id: number | null;
  conta?: string | null;
  conta_destino?: string | null;
  cartao?: string | null;
  categoria?: string | null;
  pago?: boolean;
  parcelas?: number;
  parcelas_pagas?: number;
  vencimento?: string;
  credito?: boolean;
  parcela_atual?: number;
  parcelas_total?: number;
  /** Propostas de conciliação: o tipo vem da linha do extrato. */
  tipo?: "INCOME" | "EXPENSE";
  linha_id?: number;
  chave?: string;
  nota?: string;
  ajustar_valor?: boolean;
  ajustar_data?: boolean;
  fatura?: string | null;
  /** Só em contratos: o item em frases, montadas pelo servidor. */
  detalhes?: string[];
  origem: { pagina?: number; linha?: number } | null;
  selecionada: boolean;
  revisar: boolean;
  motivo: string | null;
  candidatos: LoteCandidato[];
  editado_pelo_usuario: boolean;
};

export type LoteEfeito = {
  contas: {
    conta_id: number;
    conta: string;
    entradas_centavos: number;
    saidas_centavos: number;
    a_receber_centavos: number;
    a_pagar_centavos: number;
    saldo_atual_centavos: number;
    saldo_depois_centavos: number;
  }[];
  cartoes: { cartao_id: number; cartao: string; fatura: string; valor_centavos: number }[];
};

export type EfeitoFatura = {
  fatura: {
    mes: string;
    existe: boolean;
    vencimento: string | null;
    fechamento: string | null;
    paga: boolean;
    total_app_atual_centavos: number;
    total_a_lancar_centavos: number;
    total_app_depois_centavos: number;
    total_informado_centavos: number;
    diferenca_centavos: number;
  };
  conferencia_documento: {
    lancaveis_centavos: number;
    estornos_centavos: number;
    saldo_anterior_centavos: number;
    pagamentos_centavos: number;
    calculado_centavos: number;
    diferenca_centavos: number;
  };
  so_no_app: { id: number; data: string; descricao: string; valor_centavos: number | null }[];
  parcelas_futuras: { fatura: string; valor_centavos: number }[];
  contas: { conta_id: number; conta: string; saldo_atual_centavos: number; saldo_depois_centavos: number }[];
  avisos: string[];
};

type RetratoConciliacao = {
  linhas: number;
  pendentes: number;
  adiadas: number;
  so_no_app: number;
  saldo_banco_centavos: number | null;
  saldo_app_centavos: number;
  diferenca_centavos: number | null;
};

export type EfeitoConciliacao = {
  conciliacao_id: number;
  resolucoes: { ref: string; ok: boolean; texto: string }[];
  antes: RetratoConciliacao;
  depois: RetratoConciliacao;
  contas: { conta_id: number; conta: string; saldo_atual_centavos: number; saldo_depois_centavos: number }[];
  finalizar: boolean;
  pode_finalizar: boolean;
  impedimento_finalizar: string | null;
  avisos: string[];
};

export type ParcelaPrevista = { numero: number; vencimento: string; principal_centavos: number; juros_centavos: number; valor_centavos: number };

export type EfeitoContratos = LoteEfeito & {
  operacoes: {
    ref: string;
    ok: boolean;
    texto: string;
    proximas_ocorrencias?: string[];
    cronograma?: {
      situacao: string;
      prazo_aberto: boolean;
      saldo_devedor_centavos: number;
      parcelas_abertas: number;
      a_pagar_centavos: number;
      juros_a_pagar_centavos: number;
      proximas: ParcelaPrevista[];
      ultima: ParcelaPrevista | null;
    };
  }[];
  lancamentos_criados: number;
  lancamentos_apagados: number;
  avisos: string[];
};

/** O formato de `efeito` depende do tipo do lote. */
export type LoteDetalhe = { data: Lote; itens: LoteItem[]; efeito: LoteEfeito | EfeitoFatura | EfeitoConciliacao | EfeitoContratos | null };
