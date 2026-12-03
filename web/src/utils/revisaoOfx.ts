import type { OfxImportItem, OfxMotivoRevisao } from "../types/ofx";

const ROTULOS: Record<OfxMotivoRevisao, string> = {
  JA_CADASTRADA: "já cadastrada",
  POSSIVEL_DUPLICATA: "possível duplicata",
  LANCAMENTO_PENDENTE: "parece conta pendente",
  PAGAMENTO_DE_FATURA: "pagamento de fatura",
  TRANSFERENCIA_PROVAVEL: "provável transferência",
  SEM_CATEGORIA: "sem categoria",
};

const ORIENTACOES: Partial<Record<OfxMotivoRevisao, string>> = {
  POSSIVEL_DUPLICATA: "Já existe um lançamento parecido. Importar criaria outro.",
  LANCAMENTO_PENDENTE: "Se for a mesma conta, dê baixa no lançamento existente em vez de importar.",
  PAGAMENTO_DE_FATURA: "As compras já estão no cartão. Resolva pela conciliação em vez de importar como despesa.",
  TRANSFERENCIA_PROVAVEL: "Há um valor oposto em outra conta. Considere registrar como transferência.",
  SEM_CATEGORIA: "Escolha uma categoria ou decida importar assim.",
};

export const rotuloMotivo = (motivo: OfxMotivoRevisao | null) => (motivo ? ROTULOS[motivo] : null);

export const orientacaoMotivo = (motivo: OfxMotivoRevisao | null) => (motivo ? (ORIENTACOES[motivo] ?? null) : null);

export const paraRevisar = <T extends Pick<OfxImportItem, "status" | "revisar">>(itens: T[]) =>
  itens.filter((item) => item.status === "PENDENTE" && item.revisar);
