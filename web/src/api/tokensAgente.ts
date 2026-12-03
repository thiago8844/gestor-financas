import { api } from "../api-client";
import type { TokenAgente } from "../types/tokenAgente";

export async function getTokensAgente() {
  const response = await api.get<{ data: TokenAgente[] }>("/tokens-agente");
  return response.data.data;
}

export async function criarTokenAgente(dados: { nome: string; pode_efetivar: boolean }) {
  const response = await api.post<{ data: TokenAgente; token: string }>("/tokens-agente", dados);
  return response.data;
}

export async function revogarTokenAgente(id: number) {
  await api.delete(`/tokens-agente/${id}`);
}
