import { useQuery } from "@tanstack/react-query";
import { Link } from "react-router-dom";
import PageLayout from "../../layouts/PageLayout";
import { Listagem } from "../../components/Listagens/Listagem";
import { getLotes } from "../../api/lotes";
import { STATUS_LOTE } from "./statusLote";

export function ListagemLotes() {
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ["lotes"],
    queryFn: getLotes,
    refetchOnMount: true,
    refetchOnWindowFocus: true,
  });

  if (isError) {
    return (
      <PageLayout title="Lançamentos do Agente" backTo="/">
        <p>Erro ao buscar os lotes.</p>
        <button className="btn btn-primary" onClick={() => refetch()}>
          Tentar Novamente
        </button>
      </PageLayout>
    );
  }

  return (
    <PageLayout title="Lançamentos do Agente" backTo="/">
      <Listagem>
        <Listagem.Tabela
          headers={["Lote", "Criado em", "Status", "Itens", "Para revisar", "Ações"]}
          loading={isLoading}
          emptyMessage="Nenhum lote preparado por agente ainda"
        >
          {(data?.data ?? []).map((lote) => (
            <tr key={lote.id}>
              <td>
                {lote.titulo || lote.ref_cliente}
                {lote.tipo === "CONCILIACAO" && (
                  <div className="small text-muted">
                    Conciliação {lote.mes_referencia?.split("-").reverse().join("/")} · {lote.conta ?? "conta removida"}
                  </div>
                )}
                {lote.tipo === "CONTRATOS" && <div className="small text-muted">Recorrências e empréstimos</div>}
                {lote.tipo === "FATURA" && (
                  <div className="small text-muted">
                    Fatura {lote.mes_referencia?.split("-").reverse().join("/")} · {lote.cartao ?? "cartão removido"}
                  </div>
                )}
              </td>
              <td>{new Date(lote.criado_em).toLocaleString("pt-BR")}</td>
              <td>
                <span className={`badge ${STATUS_LOTE[lote.status].classe}`}>{STATUS_LOTE[lote.status].texto}</span>
              </td>
              <td>{lote.itens}</td>
              <td>{lote.para_revisar || "-"}</td>
              <td>
                <Link to={`/lotes/${lote.id}`} className="btn btn-sm btn-primary">
                  <i className="bi bi-eye me-1"></i>
                  Abrir
                </Link>
              </td>
            </tr>
          ))}
        </Listagem.Tabela>
      </Listagem>
    </PageLayout>
  );
}
