import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { getConexoesAgente, permitirEfetivar, revogarConexaoAgente } from "../../api/conexoesAgente";
import { useConfirmModalStore } from "../../stores/confirmModal";
import type { ConexaoAgente } from "../../types/tokenAgente";
import { toast } from "../../utils/toast";

const formatar = (data: string | null) => (data ? new Date(data).toLocaleDateString("pt-BR") : "nunca");

/** Aplicativos do navegador e do celular. Só aparece quando o servidor está com o acesso remoto ligado. */
export function ConexoesRemotas() {
  const queryClient = useQueryClient();
  const { openModal } = useConfirmModalStore();
  const { data, isError } = useQuery({ queryKey: ["conexoes-agente"], queryFn: getConexoesAgente });
  const atualizar = () => queryClient.invalidateQueries({ queryKey: ["conexoes-agente"] });

  const { mutate: alterar, isPending } = useMutation({
    mutationFn: permitirEfetivar,
    onSuccess: atualizar,
    onError: () => toast.error("Não foi possível alterar a permissão."),
  });

  const { mutate: revogar } = useMutation({
    mutationFn: revogarConexaoAgente,
    onSuccess: () => {
      toast.success("Acesso revogado.");
      atualizar();
    },
    onError: () => toast.error("Não foi possível revogar o acesso."),
  });

  const confirmarPermissao = (conexao: ConexaoAgente) => {
    if (conexao.pode_efetivar) return alterar({ id: conexao.id, pode_efetivar: false });

    openModal({
      title: "Permitir efetivar",
      message: `${conexao.nome} poderá gravar lançamentos quando você pedir no chat. Permitir?`,
      callback: () => alterar({ id: conexao.id, pode_efetivar: true }),
      autoClose: true,
    });
  };

  const confirmarRevogacao = (conexao: ConexaoAgente) =>
    openModal({
      title: "Revogar acesso",
      message: `${conexao.nome} deixa de acessar o Gestor imediatamente. Revogar?`,
      callback: () => revogar(conexao.id),
      autoClose: true,
    });

  if (isError) return <div className="alert alert-danger mt-3 mb-0">Erro ao carregar os aplicativos conectados.</div>;
  if (!data || (!data.ativo && data.data.length === 0)) return null;

  return (
    <div className="border-top mt-3 pt-3">
      <h6 className="fw-bold">Navegador e celular</h6>
      {data.endereco && (
        <p className="text-muted small">
          No claude.ai ou no ChatGPT, adicione um conector com o endereço <code>{data.endereco}</code> e entre com sua
          conta.
        </p>
      )}
      {!data.ativo && <p className="text-muted small">O acesso remoto está desligado no servidor.</p>}
      {data.data.length === 0 && <p className="text-muted small mb-0">Nenhum aplicativo conectado.</p>}

      <ul className="list-group list-group-flush">
        {data.data.map((conexao) => (
          <li key={conexao.id} className="list-group-item px-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
              <div className="fw-semibold">{conexao.nome}</div>
              <small className="text-muted">Último uso: {formatar(conexao.ultimo_uso_em)}</small>
              <div className="form-check form-switch mt-1">
                <input
                  id={`conexao_${conexao.id}`}
                  type="checkbox"
                  role="switch"
                  className="form-check-input"
                  checked={conexao.pode_efetivar}
                  disabled={isPending}
                  onChange={() => confirmarPermissao(conexao)}
                />
                <label htmlFor={`conexao_${conexao.id}`} className="form-check-label small">
                  Pode efetivar
                </label>
              </div>
            </div>
            <button type="button" className="btn btn-sm btn-outline-danger" onClick={() => confirmarRevogacao(conexao)}>
              Revogar
            </button>
          </li>
        ))}
      </ul>
    </div>
  );
}
