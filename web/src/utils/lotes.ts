import type { EfeitoConciliacao, EfeitoContratos, EfeitoFatura, Lote, LoteAcao, LoteItem } from "../types/lote";

export const ROTULO_ACAO: Record<LoteAcao, string> = {
  DESPESA: "Despesa",
  RECEITA: "Receita",
  TRANSFERENCIA: "Transferência",
  DESPESA_CARTAO: "Cartão",
  COMPRA: "Compra",
  PARCELA: "Parcela",
  ESTORNO: "Estorno",
  JUROS: "Juros",
  IOF: "IOF",
  ENCARGO: "Encargo",
  ANUIDADE: "Anuidade",
  SALDO_ANTERIOR: "Saldo anterior",
  PAGAMENTO: "Pagamento",
  PREENCHER_VALOR: "Preencher valor",
  VINCULAR: "Vincular",
  LANCAR: "Lançar",
  TRANSFERIR: "Transferência",
  PAGAR_FATURA: "Pagamento de fatura",
  ADIAR: "Adiar",
  IGNORAR_LINHA: "Ignorar linha",
  MANTER_SO_APP: "Manter só no app",
  VOLTAR_PENDENTE: "Voltar para pendente",
  CRIAR_RECORRENCIA: "Nova recorrência",
  EDITAR_RECORRENCIA: "Editar recorrência",
  PAUSAR_RECORRENCIA: "Pausar recorrência",
  REATIVAR_RECORRENCIA: "Reativar recorrência",
  VINCULAR_RECORRENCIA: "Vincular à recorrência",
  LANCAR_RECORRENCIA: "Lançar recorrência",
  CRIAR_EMPRESTIMO: "Novo empréstimo",
  EDITAR_EMPRESTIMO: "Editar empréstimo",
  REFAZER_EMPRESTIMO: "Refazer condições",
  BAIXAR_PARCELA: "Pagamento de parcela",
  REVERTER_BAIXA: "Reverter pagamento",
  PARCELA_NAO_PAGA: "Parcela não paga",
  AMORTIZAR: "Amortização",
  AUMENTAR: "Aumento do empréstimo",
  ENCERRAR_EMPRESTIMO: "Encerrar empréstimo",
  CANCELAR_EMPRESTIMO: "Cancelar empréstimo",
};

/** Dúvidas em que insistir não adianta: a proposta não passa como está. */
export const semComoAplicar = (motivo: string | null) => motivo === "PROPOSTA_INVALIDA" || motivo === "LINHA_JA_RESOLVIDA";

/** Entram na conferência do total, mas nunca viram lançamento. */
export const soConferencia = (acao: LoteAcao) => acao === "SALDO_ANTERIOR" || acao === "PAGAMENTO";

const MOTIVOS: Record<string, [rotulo: string, orientacao: string]> = {
  POSSIVEL_DUPLICATA: ["possível duplicata", "Já existe um lançamento parecido. Lançar criaria outro."],
  LANCAMENTO_PENDENTE: ["parece conta pendente", "Se for a mesma conta, dê baixa no lançamento existente em vez de lançar."],
  PAGAMENTO_DE_FATURA: ["pagamento de fatura", "As compras já estão no cartão. Pague a fatura pela tela do cartão."],
  TRANSFERENCIA_PROVAVEL: ["provável transferência", "Há um valor oposto em outra conta. Confira se não é uma transferência."],
  REPETIDO_NO_LOTE: ["repetido no lote", "Há outro item igual neste lote."],
  FATURA_JA_PAGA: ["fatura já paga", "A compra entraria em uma fatura que já tem pagamento."],
  LEITURA_INCERTA: ["leitura incerta", "O agente não leu o documento com segurança. Confira valor e data."],
  PROPOSTA_INVALIDA: ["não passa", "A conciliação recusa esta proposta como está."],
  LINHA_JA_RESOLVIDA: ["linha já resolvida", "Esta linha do extrato ganhou destino depois que a proposta foi feita."],
  ALTERA_LANCAMENTO: ["altera lançamento", "Um lançamento que já existe será modificado."],
  AJUSTE_NA_FATURA: ["ajuste na fatura", "O débito do banco difere da fatura: a diferença será lançada nela."],
  PAGAMENTO_PARCIAL: ["pagamento parcial", "O débito é menor que a fatura: o restante vai para a próxima."],
  SEM_CATEGORIA: ["sem categoria", "Escolha uma categoria ou decida lançar assim."],
  JA_NA_FATURA: ["já na fatura", "Esta linha já está lançada nesta fatura."],
  VALOR_DIFERENTE: ["valor diferente", "Há um lançamento parecido com outro valor. Corrija-o na fatura em vez de lançar outro."],
  OUTRA_FATURA: ["em outra fatura", "A compra parece estar lançada em outra fatura. Lançar criaria outra."],
  SERIE_EXISTENTE: ["parcelamento já lançado", "Este parcelamento já existe. Lançar criaria uma segunda série."],
  LANCAMENTO_SEM_VALOR: ["lançamento sem valor", "Há uma recorrência sem valor nesta fatura. Peça ao agente para preenchê-la em vez de lançar."],
};

export const rotuloMotivoLote = (motivo: string | null) => (motivo ? (MOTIVOS[motivo]?.[0] ?? motivo) : null);

export const orientacaoMotivoLote = (motivo: string | null) => (motivo ? (MOTIVOS[motivo]?.[1] ?? null) : null);

export type FormItemLote = {
  descricao: string;
  valor: string;
  data: string;
  conta_id: string;
  cartao_id: string;
  conta_destino_id: string;
  category_id: string;
  budget_id: string;
  parcelas: string;
  parcelas_pagas: string;
  parcela_atual: string;
  parcelas_total: string;
  pago: boolean;
};

export const paraFormulario = (item: LoteItem): FormItemLote => ({
  descricao: item.descricao,
  valor: ((item.valor_centavos ?? 0) / 100).toFixed(2),
  data: item.data,
  conta_id: String(item.conta_id ?? ""),
  cartao_id: String(item.cartao_id ?? ""),
  conta_destino_id: String(item.conta_destino_id ?? ""),
  category_id: String(item.category_id ?? ""),
  budget_id: String(item.budget_id ?? ""),
  parcelas: String(item.parcelas ?? 1),
  parcelas_pagas: String(item.parcelas_pagas ?? 0),
  parcela_atual: String(item.parcela_atual ?? ""),
  parcelas_total: String(item.parcelas_total ?? ""),
  pago: item.pago ?? false,
});

const numero = (valor: string) => (valor ? Number(valor) : null);

/** Só o que mudou vai para o servidor; `null` quando não há nada para salvar. */
export function montarEdicao(item: LoteItem, form: FormItemLote): Record<string, unknown> | null {
  const antes = paraFormulario(item);
  const mudou = (campo: keyof FormItemLote) => antes[campo] !== form[campo];
  const edicao: Record<string, unknown> = {};

  if (mudou("descricao")) edicao.descricao = form.descricao;
  if (mudou("data")) edicao.data = form.data;
  if (mudou("valor")) edicao.valor_centavos = Math.round(Number(form.valor) * 100);

  for (const campo of ["conta_id", "cartao_id", "conta_destino_id", "category_id", "budget_id"] as const) {
    if (mudou(campo)) edicao[campo] = numero(form[campo]);
  }

  const emConta = item.acao === "DESPESA" || item.acao === "RECEITA";

  for (const campo of ["parcelas", "parcela_atual", "parcelas_total"] as const) {
    if (mudou(campo)) edicao[campo] = Number(form[campo]);
  }

  // Em conta, à vista e parcelado informam o pagamento de formas diferentes.
  if (emConta && (mudou("parcelas") || mudou("pago") || mudou("parcelas_pagas"))) {
    if (Number(form.parcelas) > 1) edicao.parcelas_pagas = Number(form.parcelas_pagas);
    else edicao.pago = form.pago;
  }

  return Object.keys(edicao).length ? edicao : null;
}

/** As duas conferências da fatura: a leitura do documento e o total no app. */
export const faturaFecha = (efeito: EfeitoFatura) =>
  efeito.fatura.diferenca_centavos === 0 && efeito.conferencia_documento.diferenca_centavos === 0;

/** Por que o botão Efetivar está bloqueado; `null` quando está liberado. */
export function bloqueioEfetivar(lote: Lote, efeito: EfeitoFatura | EfeitoConciliacao | EfeitoContratos | null): string | null {
  if (lote.para_revisar > 0) return "Decida os itens para revisar antes";

  if (lote.tipo === "CONCILIACAO") return bloqueioConciliacao(lote, efeito as EfeitoConciliacao | null);

  if (lote.tipo === "CONTRATOS" && (efeito as EfeitoContratos | null)?.operacoes.some((o) => !o.ok)) return "Há itens que o Gestor recusa";

  if (lote.tipo !== "FATURA") return lote.selecionados === 0 ? "Nenhum item selecionado" : null;

  // Fatura em que tudo já está no app ainda vale efetivar: registra a conferência.
  if (lote.itens === 0) return "Este lote ainda não tem itens";
  if (!efeito) return "O cartão deste lote não existe mais";
  if (!faturaFecha(efeito as EfeitoFatura) && !lote.justificativa?.trim()) return "O total não fecha: corrija as linhas ou registre a justificativa";

  return null;
}

function bloqueioConciliacao(lote: Lote, efeito: EfeitoConciliacao | null): string | null {
  if (!efeito) return "A conciliação deste lote foi excluída ou já está finalizada";
  // Sem propostas ainda dá para fechar o mês.
  if (lote.selecionados === 0 && !lote.finalizar) return "Nenhuma proposta selecionada";
  if (efeito.resolucoes.some((r) => !r.ok)) return "Há propostas que a conciliação recusa";
  if (lote.finalizar && !efeito.pode_finalizar) return efeito.impedimento_finalizar ?? "Ainda não dá para finalizar";

  return null;
}
