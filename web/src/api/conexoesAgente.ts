import { api } from "../api-client";
import type { ConexaoAgente, ConexoesAgente } from "../types/tokenAgente";

export async function getConexoesAgente() {
  const response = await api.get<ConexoesAgente>("/conexoes-agente");
  return response.data;
}

export async function permitirEfetivar({ id, pode_efetivar }: { id: number; pode_efetivar: boolean }) {
  const response = await api.patch<{ data: ConexaoAgente }>(`/conexoes-agente/${id}`, { pode_efetivar });
  return response.data.data;
}

export async function revogarConexaoAgente(id: number) {
  await api.delete(`/conexoes-agente/${id}`);
}
