import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { criarTokenAgente, getTokensAgente, revogarTokenAgente } from "../../api/tokensAgente";
import { useConfirmModalStore } from "../../stores/confirmModal";
import type { TokenAgente } from "../../types/tokenAgente";
import { toast } from "../../utils/toast";
import { ConexoesRemotas } from "./ConexoesRemotas";

const formatar = (data: string | null) => (data ? new Date(data).toLocaleDateString("pt-BR") : "nunca");

/** Tokens que ligam Claude Desktop ou Codex ao Gestor. */
export function CardAcessoAgentes() {
  const queryClient = useQueryClient();
  const { openModal } = useConfirmModalStore();
  const [nome, setNome] = useState("");
  const [podeEfetivar, setPodeEfetivar] = useState(false);
  // O token só existe nesta tela, logo após criar: o servidor guarda apenas o hash.
  const [tokenCriado, setTokenCriado] = useState<string | null>(null);

  const { data: tokens = [], isError } = useQuery({ queryKey: ["tokens-agente"], queryFn: getTokensAgente });
  const atualizar = () => queryClient.invalidateQueries({ queryKey: ["tokens-agente"] });

  const { mutate: criar, isPending } = useMutation({
    mutationFn: criarTokenAgente,
    onSuccess: (resposta) => {
      setTokenCriado(resposta.token);
      setNome("");
      setPodeEfetivar(false);
      atualizar();
    },
    onError: () => toast.error("Não foi possível criar o token."),
  });

  const { mutate: revogar } = useMutation({
    mutationFn: revogarTokenAgente,
    onSuccess: () => {
      toast.success("Acesso revogado.");
      atualizar();
    },
    onError: () => toast.error("Não foi possível revogar o acesso."),
  });

  const enviar = (evento: FormEvent) => {
    evento.preventDefault();
    if (nome.trim()) criar({ nome: nome.trim(), pode_efetivar: podeEfetivar });
  };

  const confirmarRevogacao = (token: TokenAgente) =>
    openModal({
      title: "Revogar acesso",
      message: "O agente que usa este token deixa de acessar o Gestor imediatamente. Revogar?",
      callback: () => revogar(token.id),
      autoClose: true,
    });

  const copiar = async () => {
    try {
      await navigator.clipboard.writeText(tokenCriado ?? "");
      toast.success("Token copiado.");
    } catch {
      toast.error("Não foi possível copiar. Selecione o texto e copie manualmente.");
    }
  };

  return (
    <div className="container mt-4 mb-4" style={{ maxWidth: 720 }}>
      <h5 className="fw-bold mb-3">
        <i className="bi bi-robot me-2 text-primary"></i>
        Acesso de agentes
      </h5>

      <div className="card shadow-sm border-0">
        <div className="card-body">
          <p className="text-muted small">
            Gere um token para o Claude Desktop ou o Codex prepararem rascunhos aqui. Vale por 90 dias.
          </p>

          <form onSubmit={enviar} className="row g-2 align-items-end mb-3">
            <div className="col-12 col-md">
              <label htmlFor="token_nome" className="form-label small mb-0">
                Nome
              </label>
              <input
                id="token_nome"
                className="form-control"
                value={nome}
                maxLength={60}
                placeholder="Claude Desktop"
                onChange={(e) => setNome(e.target.value)}
              />
            </div>
            <div className="col-12 col-md-auto">
              <button type="submit" className="btn btn-primary w-100" disabled={isPending || !nome.trim()}>
                Gerar token
              </button>
            </div>
            <div className="col-12">
              <div className="form-check">
                <input
                  id="token_efetivar"
                  type="checkbox"
                  className="form-check-input"
                  checked={podeEfetivar}
                  onChange={(e) => setPodeEfetivar(e.target.checked)}
                />
                <label htmlFor="token_efetivar" className="form-check-label">
                  Permitir efetivar (gravar lançamentos quando eu pedir no chat)
                </label>
              </div>
              <div className="form-text">Sem isso o agente só cria rascunhos, e você confirma aqui na tela.</div>
            </div>
          </form>

          {tokenCriado && (
            <div className="alert alert-warning">
              <strong>Copie agora: este token não será mostrado de novo.</strong>
              <div className="input-group mt-2">
                <input className="form-control font-monospace" readOnly value={tokenCriado} aria-label="Token gerado" />
                <button type="button" className="btn btn-outline-secondary" onClick={copiar}>
                  Copiar
                </button>
                <button type="button" className="btn btn-outline-secondary" onClick={() => setTokenCriado(null)}>
                  Ocultar
                </button>
              </div>
            </div>
          )}

          {isError && <div className="alert alert-danger">Erro ao carregar os acessos.</div>}

          <ul className="list-group list-group-flush">
            {tokens.map((token) => (
              <li key={token.id} className="list-group-item px-0 d-flex justify-content-between align-items-center gap-2">
                <div>
                  <div className="fw-semibold">
                    {token.nome}
                    <span className={`badge ms-2 ${token.pode_efetivar ? "text-bg-warning" : "text-bg-secondary"}`}>
                      {token.pode_efetivar ? "pode efetivar" : "só rascunho"}
                    </span>
                  </div>
                  <small className="text-muted">
                    Último uso: {formatar(token.ultimo_uso_em)} · Expira em: {formatar(token.expira_em)}
                  </small>
                </div>
                <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => confirmarRevogacao(token)}>
                  Revogar
                </button>
              </li>
            ))}
          </ul>

          <ConexoesRemotas />
        </div>
      </div>
    </div>
  );
}
