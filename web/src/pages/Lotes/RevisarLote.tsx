import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Link, useParams } from "react-router-dom";
import PageLayout from "../../layouts/PageLayout";
import { atualizarItemLote, atualizarLote, baixarDocumentoLote, descartarLote, desfazerLote, efetivarLote, getLote } from "../../api/lotes";
import { useFormularioTransacao } from "../../hooks/useFormularioDespesa";
import { useConfirmModalStore } from "../../stores/confirmModal";
import type { EfeitoConciliacao, EfeitoContratos, EfeitoFatura, LoteEfeito } from "../../types/lote";
import { bloqueioEfetivar } from "../../utils/lotes";
import { toast } from "../../utils/toast";
import { ConferenciaFatura } from "./ConferenciaFatura";
import { EnsaioConciliacao } from "./EnsaioConciliacao";
import { EnsaioContratos } from "./EnsaioContratos";
import { ItemLoteCard } from "./ItemLoteCard";
import { reais } from "./formatos";
import { STATUS_LOTE } from "./statusLote";

export function RevisarLote() {
  const loteId = Number(useParams().id);
  const queryClient = useQueryClient();
  const { openModal } = useConfirmModalStore();
  const { contas, cartoes, categorias, orcamentos } = useFormularioTransacao();
  const [soRevisar, setSoRevisar] = useState(false);

  const { data, isLoading, isError } = useQuery({
    queryKey: ["lotes", loteId],
    queryFn: () => getLote(loteId),
    enabled: !!loteId,
    refetchOnWindowFocus: true,
  });

  // O agente pode ter mexido no lote: em sucesso ou erro, lê de novo.
  const invalidar = () => queryClient.invalidateQueries({ queryKey: ["lotes"] });

  const aoFalhar = (titulo: string) => (erro: unknown) => {
    const mensagem = (erro as { response?: { data?: { message?: string } } }).response?.data?.message;
    toast.error(titulo, { message: mensagem ?? "Sem resposta do servidor. Confira o lote antes de repetir." });
    invalidar();
  };

  const aoConcluir = (titulo: string) => () => {
    toast.success(titulo);
    // Saldos, listagens e faturas mudam junto.
    queryClient.invalidateQueries();
  };

  const { mutate: salvar, isPending: salvando } = useMutation({
    mutationFn: ({ itemId, dados }: { itemId: number; dados: Record<string, unknown> }) => atualizarItemLote(loteId, itemId, dados),
    onSuccess: invalidar,
    onError: aoFalhar("Não foi possível salvar o item"),
  });

  const { mutate: conferir, isPending: conferindo } = useMutation({
    mutationFn: (dados: Parameters<typeof atualizarLote>[1]) => atualizarLote(loteId, dados),
    onSuccess: invalidar,
    onError: aoFalhar("Não foi possível salvar a conferência"),
  });

  const { mutate: efetivar, isPending: efetivando } = useMutation({
    mutationFn: (versao: number) => efetivarLote(loteId, versao),
    onSuccess: aoConcluir("Lançamentos gravados"),
    onError: aoFalhar("Não foi possível efetivar o lote"),
  });

  const { mutate: desfazer, isPending: desfazendo } = useMutation({
    mutationFn: () => desfazerLote(loteId),
    onSuccess: aoConcluir("Lote desfeito"),
    onError: aoFalhar("Não foi possível desfazer o lote"),
  });

  const { mutate: descartar, isPending: descartando } = useMutation({
    mutationFn: (versao: number) => descartarLote(loteId, versao),
    onSuccess: aoConcluir("Lote descartado"),
    onError: aoFalhar("Não foi possível descartar o lote"),
  });

  if (isError) {
    return (
      <PageLayout title="Lote" backTo="/lotes">
        <div className="alert alert-danger">Erro ao carregar o lote.</div>
      </PageLayout>
    );
  }

  if (isLoading || !data) {
    return (
      <PageLayout title="Lote" backTo="/lotes" loading>
        <></>
      </PageLayout>
    );
  }

  const { data: lote, itens } = data;
  const deFatura = lote.tipo === "FATURA";
  const deConciliacao = lote.tipo === "CONCILIACAO";
  const efeito = lote.tipo === "AVULSO" ? (data.efeito as LoteEfeito | null) : null;
  const efeitoFatura = deFatura ? (data.efeito as EfeitoFatura | null) : null;
  const efeitoConciliacao = deConciliacao ? (data.efeito as EfeitoConciliacao | null) : null;
  const deContratos = lote.tipo === "CONTRATOS";
  const efeitoContratos = deContratos ? (data.efeito as EfeitoContratos | null) : null;
  const bloqueio = bloqueioEfetivar(lote, efeitoFatura ?? efeitoConciliacao ?? efeitoContratos);
  const rascunho = lote.status === "RASCUNHO";
  const visiveis = soRevisar ? itens.filter((item) => item.revisar) : itens;
  const ocupado = salvando || conferindo || efetivando || desfazendo || descartando;

  return (
    <PageLayout title={lote.titulo || lote.ref_cliente} backTo="/lotes">
      <div className="d-flex flex-wrap align-items-center gap-3 mb-3">
        <span className={`badge ${STATUS_LOTE[lote.status].classe}`}>{STATUS_LOTE[lote.status].texto}</span>
        <span className="text-muted small">
          {lote.selecionados} de {lote.itens} item(ns) selecionado(s)
        </span>
        {lote.documento && (
          <button
            type="button"
            className="btn btn-sm btn-link"
            onClick={() => baixarDocumentoLote(lote.id, lote.documento!.nome).catch(() => toast.error("Não foi possível baixar o documento"))}
          >
            <i className="bi bi-paperclip me-1"></i>
            {lote.documento.nome}
          </button>
        )}
        {rascunho && lote.para_revisar > 0 && (
          <button type="button" className={`btn btn-sm ${soRevisar ? "btn-warning" : "btn-outline-warning"}`} onClick={() => setSoRevisar(!soRevisar)}>
            Revisar ({lote.para_revisar})
          </button>
        )}
      </div>

      {deFatura && (
        <p className="mb-3">
          <strong>{lote.cartao ?? "Cartão removido"}</strong> · fatura {lote.mes_referencia?.split("-").reverse().join("/")}
          {!rascunho && ` · total informado ${reais(lote.total_informado_centavos ?? 0)}`}
          {!rascunho && lote.justificativa && ` · justificativa: ${lote.justificativa}`}
        </p>
      )}

      {efeitoFatura && (
        <ConferenciaFatura
          key={lote.versao}
          lote={lote}
          efeito={efeitoFatura}
          salvando={ocupado}
          onSalvar={(dados) => conferir({ versao: lote.versao, ...dados })}
        />
      )}

      {deConciliacao && (
        <p className="mb-3">
          <strong>{lote.conta ?? "Conta removida"}</strong> · conciliação {lote.mes_referencia?.split("-").reverse().join("/")}
          {lote.conciliacao_id && (
            <Link to={`/conciliacao/${lote.conciliacao_id}`} className="ms-2">
              Abrir a conciliação
            </Link>
          )}
        </p>
      )}

      {efeitoConciliacao && (
        <EnsaioConciliacao
          efeito={efeitoConciliacao}
          itens={itens}
          salvando={ocupado}
          onFinalizar={(finalizar) => conferir({ versao: lote.versao, finalizar })}
        />
      )}

      {itens.length === 0 && <p className="text-muted">Este lote ainda não tem itens.</p>}

      {visiveis.map((item) => (
        <ItemLoteCard
          key={item.id}
          item={item}
          deFatura={deFatura}
          deConciliacao={deConciliacao}
          editavel={rascunho}
          salvando={ocupado}
          contas={contas}
          cartoes={cartoes}
          categorias={categorias}
          orcamentos={orcamentos}
          onSalvar={(dados) => salvar({ itemId: item.id, dados })}
        />
      ))}

      {efeito && (efeito.contas.length > 0 || efeito.cartoes.length > 0) && (
        <div className="card mt-3">
          <div className="card-body">
            <h6 className="card-title">O que acontece ao efetivar</h6>
            {efeito.contas.map((c) => (
              <div key={c.conta_id} className="small">
                <strong>{c.conta}:</strong> saldo {reais(c.saldo_atual_centavos)} → {reais(c.saldo_depois_centavos)}
                {c.a_pagar_centavos > 0 && ` · ${reais(c.a_pagar_centavos)} a pagar`}
                {c.a_receber_centavos > 0 && ` · ${reais(c.a_receber_centavos)} a receber`}
              </div>
            ))}
            {efeito.cartoes.map((c) => (
              <div key={`${c.cartao_id}-${c.fatura}`} className="small">
                <strong>{c.cartao}</strong>, fatura {c.fatura.split("-").reverse().join("/")}: {reais(c.valor_centavos)}
              </div>
            ))}
          </div>
        </div>
      )}

      {efeitoContratos && <EnsaioContratos efeito={efeitoContratos} itens={itens} />}

      <div className="d-flex flex-wrap justify-content-end gap-2 my-4">
        {rascunho && (
          <>
            <button
              type="button"
              className="btn btn-outline-danger"
              disabled={ocupado}
              onClick={() =>
                openModal({
                  title: "Descartar lote",
                  message: "O rascunho será abandonado e nada será lançado. Continuar?",
                  callback: () => descartar(lote.versao),
                  autoClose: true,
                })
              }
            >
              Descartar
            </button>
            <button
              type="button"
              className="btn btn-success"
              disabled={ocupado || bloqueio !== null}
              title={bloqueio ?? undefined}
              onClick={() =>
                openModal({
                  title: "Efetivar lote",
                  message: deContratos
                    ? "As recorrências e os empréstimos serão gravados como mostrado. Confirmar?"
                    : deConciliacao
                    ? `As propostas selecionadas serão gravadas${lote.finalizar ? " e o mês será finalizado" : ""}. Confirmar?`
                    : deFatura
                    ? "Os itens selecionados serão lançados na fatura e a conferência será registrada. Confirmar?"
                    : "Os itens selecionados serão gravados como lançamentos. Confirmar?",
                  callback: () => efetivar(lote.versao),
                  autoClose: true,
                })
              }
            >
              <i className="bi bi-check2 me-1"></i>
              Efetivar
            </button>
          </>
        )}
        {lote.status === "EFETIVADO" && deConciliacao && <span className="small text-muted">Para desfazer, use a tela da conciliação.</span>}
        {lote.status === "EFETIVADO" && !deConciliacao && (
          <button
            type="button"
            className="btn btn-outline-danger"
            disabled={ocupado}
            onClick={() =>
              openModal({
                title: "Desfazer lote",
                message: deContratos
                  ? "Recorrências e empréstimos voltam ao que eram antes deste lote, junto com os lançamentos. Continuar?"
                  : "Os lançamentos criados por este lote serão apagados. Continuar?",
                callback: () => desfazer(),
                autoClose: true,
              })
            }
          >
            <i className="bi bi-arrow-counterclockwise me-1"></i>
            Desfazer
          </button>
        )}
      </div>
    </PageLayout>
  );
}
