import { api } from "../api-client";
import type { Lote, LoteDetalhe } from "../types/lote";

export async function getLotes() {
  const response = await api.get<{ data: Lote[] }>("/lotes");
  return response.data;
}

export async function getLote(id: number) {
  const response = await api.get<LoteDetalhe>(`/lotes/${id}`);
  return response.data;
}

export async function atualizarItemLote(loteId: number, itemId: number, dados: Record<string, unknown>) {
  const response = await api.patch<LoteDetalhe>(`/lotes/${loteId}/itens/${itemId}`, dados);
  return response.data;
}

export type DadosDoLote =
  | { versao: number; total_informado_centavos: number; justificativa: string | null }
  | { versao: number; finalizar: boolean };

/** Total e justificativa de um lote de fatura; finalizar, de um lote de conciliação. */
export async function atualizarLote(id: number, dados: DadosDoLote) {
  const response = await api.patch<LoteDetalhe>(`/lotes/${id}`, dados);
  return response.data;
}

export async function efetivarLote(id: number, versao: number) {
  const response = await api.post(`/lotes/${id}/efetivar`, { versao });
  return response.data;
}

export async function desfazerLote(id: number) {
  const response = await api.post(`/lotes/${id}/desfazer`);
  return response.data;
}

export async function descartarLote(id: number, versao: number) {
  const response = await api.delete(`/lotes/${id}`, { data: { versao } });
  return response.data;
}

/** O documento só sai pela API autenticada, por isso o download passa pelo axios. */
export async function baixarDocumentoLote(id: number, nome: string) {
  const response = await api.get<Blob>(`/lotes/${id}/documento`, { responseType: "blob" });
  const url = URL.createObjectURL(response.data);
  const link = document.createElement("a");
  link.href = url;
  link.download = nome;
  link.click();
  URL.revokeObjectURL(url);
}
