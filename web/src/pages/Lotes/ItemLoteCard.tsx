import { useState, type FormEvent } from "react";
import type { Categoria } from "../../api/categoria";
import type { Orcamento } from "../../types/orcamento";
import type { LoteItem } from "../../types/lote";
import { dataBr, reais } from "./formatos";
import { montarEdicao, orientacaoMotivoLote, paraFormulario, ROTULO_ACAO, rotuloMotivoLote, semComoAplicar, soConferencia, type FormItemLote } from "../../utils/lotes";

type Opcao = { id: number; name: string };

type Props = {
  item: LoteItem;
  deFatura: boolean;
  deConciliacao: boolean;
  editavel: boolean;
  salvando: boolean;
  contas: Opcao[];
  cartoes: Opcao[];
  categorias: Categoria[];
  orcamentos: Orcamento[];
  onSalvar: (dados: Record<string, unknown>) => void;
};

export function ItemLoteCard({ item, deFatura, deConciliacao, editavel, salvando, contas, cartoes, categorias, orcamentos, onSalvar }: Props) {
  const [form, setForm] = useState<FormItemLote | null>(null);
  // Contratos chegam descritos pelo servidor; aqui só se decide lançar ou não (o ajuste é pelo chat).
  const contrato = item.detalhes !== undefined;
  const emConta = item.acao === "DESPESA" || item.acao === "RECEITA";
  const transferencia = item.acao === "TRANSFERENCIA" || item.acao === "TRANSFERIR";
  const conferencia = soConferencia(item.acao);
  const entrada = item.acao === "RECEITA" || item.acao === "ESTORNO" || item.acao === "PAGAMENTO" || item.credito || item.tipo === "INCOME";
  // Em conciliação, só o que cria lançamento tem o que editar; o resto se troca pelo chat.
  const editarItem = !contrato && (!deConciliacao || item.acao === "LANCAR" || item.acao === "TRANSFERIR");
  const classificavel = !transferencia && !conferencia && item.acao !== "PREENCHER_VALOR";
  const comOrcamento = classificavel && !item.credito && item.acao !== "ESTORNO" && item.tipo !== "INCOME";
  // Num contrato, "parcelas" é o prazo do empréstimo, não uma divisão do valor.
  const parcelas = contrato ? 1 : (item.parcelas ?? 1);

  const destino = item.cartao ?? (transferencia ? `${item.conta} → ${item.conta_destino}` : item.conta);
  const situacao = !emConta ? null : parcelas > 1 ? `${item.parcelas_pagas ?? 0} paga(s)` : item.pago ? "pago" : "pendente";

  const campo = (nome: keyof FormItemLote, rotulo: string, tipo: string, extras: Record<string, unknown> = {}) => (
    <div className="col-12 col-md-4">
      <label className="form-label small">{rotulo}</label>
      <input
        type={tipo}
        className="form-control form-control-sm"
        value={String(form![nome])}
        onChange={(e) => setForm({ ...form!, [nome]: e.target.value })}
        required
        {...extras}
      />
    </div>
  );

  const selecao = (nome: keyof FormItemLote, rotulo: string, opcoes: Opcao[], vazio: string | null) => (
    <div className="col-12 col-md-4">
      <label className="form-label small">{rotulo}</label>
      <select
        className="form-select form-select-sm"
        value={String(form![nome])}
        onChange={(e) => setForm({ ...form!, [nome]: e.target.value })}
        required={vazio === null}
      >
        <option value="">{vazio ?? "Selecione"}</option>
        {opcoes.map((opcao) => (
          <option key={opcao.id} value={opcao.id}>
            {opcao.name}
          </option>
        ))}
      </select>
    </div>
  );

  const salvar = (evento: FormEvent) => {
    evento.preventDefault();
    const edicao = montarEdicao(item, form!);
    if (edicao) onSalvar(edicao);
    setForm(null);
  };

  return (
    <div className={`card mb-2 ${item.revisar ? "border-warning" : ""} ${item.selecionada ? "" : "opacity-75"}`}>
      <div className="card-body py-2">
        <div className="d-flex align-items-start gap-3">
          <input
            type="checkbox"
            className="form-check-input mt-1"
            checked={item.selecionada}
            disabled={!editavel || salvando || conferencia}
            onChange={() => onSalvar({ decisao: item.selecionada ? "IGNORAR" : "IMPORTAR" })}
            aria-label={`${deConciliacao ? "Aplicar" : "Lançar"} ${item.descricao}`}
          />
          <div className="flex-grow-1">
            <div className="d-flex flex-wrap justify-content-between gap-2">
              <strong>{item.descricao}</strong>
              {item.valor_centavos !== null && (
                <span className={`fw-bold ${transferencia || contrato ? "" : entrada ? "text-success" : "text-danger"}`}>
                  {reais(item.valor_centavos)}
                  {parcelas > 1 && ` em ${parcelas}x`}
                </span>
              )}
            </div>
            {contrato ? (
              <div className="small text-muted">
                {ROTULO_ACAO[item.acao]} · {item.detalhes!.join(" · ")}
              </div>
            ) : (
              <div className="small text-muted">
                {ROTULO_ACAO[item.acao]}
                {item.parcelas_total && ` ${item.parcela_atual}/${item.parcelas_total}`}
                {conferencia && " (só confere o total)"}
                {item.credito && " (crédito)"} · {dataBr(item.data)}
                {!deFatura && !deConciliacao && ` · ${destino}`}
                {item.acao === "TRANSFERIR" && ` · outra conta: ${item.conta_destino}`}
                {item.fatura && ` · fatura ${item.fatura}`}
                {item.ajustar_valor && " · corrige o valor"}
                {item.ajustar_data && " · corrige a data"}
                {item.nota && ` · motivo: ${item.nota}`}
                {item.categoria && ` · ${item.categoria}`}
                {situacao && ` · ${situacao}`}
                {item.vencimento && ` · vence ${dataBr(item.vencimento)}`}
                {item.origem?.pagina && ` · página ${item.origem.pagina}`}
                {item.origem?.linha && ` · linha ${item.origem.linha}`}
              </div>
            )}
            {!item.selecionada && !item.revisar && item.motivo && (
              <span className="badge text-bg-light border me-2">{rotuloMotivoLote(item.motivo)}</span>
            )}
            {item.editado_pelo_usuario && <span className="badge text-bg-light border me-2">editado por você</span>}

            {editavel && item.revisar && (
              <div className="alert alert-warning py-2 mt-2 mb-0">
                <div className="small">
                  <strong>Revisar: {rotuloMotivoLote(item.motivo)}.</strong> {orientacaoMotivoLote(item.motivo)}
                </div>
                {item.candidatos.map((candidato, i) => (
                  <div key={candidato.id ?? `c${i}`} className="small">
                    {dataBr(candidato.data)} · {candidato.descricao}
                    {candidato.valor_centavos > 0 && ` · ${reais(candidato.valor_centavos)}`}
                  </div>
                ))}
                <div className="d-flex gap-2 mt-2">
                  {!conferencia && !semComoAplicar(item.motivo) && (
                    <button type="button" className="btn btn-sm btn-outline-primary" disabled={salvando} onClick={() => onSalvar({ decisao: "IMPORTAR" })}>
                      {deConciliacao ? "Aplicar mesmo assim" : "Lançar mesmo assim"}
                    </button>
                  )}
                  <button type="button" className="btn btn-sm btn-outline-secondary" disabled={salvando} onClick={() => onSalvar({ decisao: "IGNORAR" })}>
                    {conferencia ? "Conferido" : deConciliacao ? "Não aplicar" : "Não lançar"}
                  </button>
                </div>
              </div>
            )}
          </div>
          {editavel && editarItem && (
            <button
              type="button"
              className="btn btn-sm btn-outline-secondary"
              aria-label={`Editar ${item.descricao}`}
              onClick={() => setForm(form ? null : paraFormulario(item))}
            >
              <i className="bi bi-pencil"></i>
            </button>
          )}
        </div>

        {editavel && form && (
          <form className="row g-2 mt-1" onSubmit={salvar}>
            {campo("descricao", "Descrição", "text", { maxLength: 255 })}
            {!deConciliacao && campo("valor", deFatura ? "Valor da linha" : "Valor total", "number", { min: "0.01", step: "0.01" })}
            {!deConciliacao && campo("data", "Data", "date")}
            {!deFatura && !deConciliacao &&
              (item.acao === "DESPESA_CARTAO" ? selecao("cartao_id", "Cartão", cartoes, null) : selecao("conta_id", transferencia ? "Conta de origem" : "Conta", contas, null))}
            {transferencia && selecao("conta_destino_id", deConciliacao ? "Outra conta" : "Conta de destino", contas, null)}
            {classificavel && selecao("category_id", "Categoria", categorias, "Sem categoria")}
            {comOrcamento && selecao("budget_id", "Orçamento", orcamentos, "Sem orçamento")}
            {!deFatura && !deConciliacao && !transferencia && !item.credito && campo("parcelas", "Parcelas", "number", { min: 1, max: 60 })}
            {item.acao === "PARCELA" && campo("parcela_atual", "Parcela nº", "number", { min: 1, max: form.parcelas_total })}
            {item.acao === "PARCELA" && campo("parcelas_total", "De quantas", "number", { min: 2, max: 60 })}
            {emConta && Number(form.parcelas) > 1 && campo("parcelas_pagas", "Parcelas já pagas", "number", { min: 0, max: form.parcelas })}
            {emConta && Number(form.parcelas) <= 1 && (
              <div className="col-12 col-md-4 d-flex align-items-end">
                <label className="form-check">
                  <input type="checkbox" className="form-check-input" checked={form.pago} onChange={(e) => setForm({ ...form, pago: e.target.checked })} />
                  <span className="form-check-label small">Já está pago/recebido</span>
                </label>
              </div>
            )}
            <div className="col-12 text-end">
              <button type="submit" className="btn btn-sm btn-primary" disabled={salvando}>
                Salvar
              </button>
            </div>
          </form>
        )}
      </div>
    </div>
  );
}
