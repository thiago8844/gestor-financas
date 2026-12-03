import type { LoteStatus } from "../../types/lote";

export const STATUS_LOTE: Record<LoteStatus, { texto: string; classe: string }> = {
  RASCUNHO: { texto: "Em revisão", classe: "text-bg-warning" },
  EFETIVADO: { texto: "Efetivado", classe: "text-bg-success" },
  DESFEITO: { texto: "Desfeito", classe: "text-bg-secondary" },
  DESCARTADO: { texto: "Descartado", classe: "text-bg-light border" },
};
