import { useState, type FormEvent } from "react";
import type { EfeitoFatura, Lote } from "../../types/lote";
import { faturaFecha } from "../../utils/lotes";
import { dataBr, reais } from "./formatos";

type Props = {
  lote: Lote;
  efeito: EfeitoFatura;
  salvando: boolean;
  onSalvar: (dados: { total_informado_centavos: number; justificativa: string | null }) => void;
};

const mesBr = (mes: string) => mes.split("-").reverse().join("/");

/** As duas conferências de um rascunho de fatura, com o total e a justificativa editáveis. */
export function ConferenciaFatura({ lote, efeito, salvando, onSalvar }: Props) {
  const [total, setTotal] = useState((efeito.fatura.total_informado_centavos / 100).toFixed(2));
  const [justificativa, setJustificativa] = useState(lote.justificativa ?? "");
  const { fatura, conferencia_documento: documento } = efeito;
  const fecha = faturaFecha(efeito);

  const linha = (rotulo: string, centavos: number, destaque = false) => (
    <div className={`d-flex justify-content-between gap-3 ${destaque ? "fw-bold border-top mt-1 pt-1" : ""}`}>
      <span>{rotulo}</span>
      <span>{reais(centavos)}</span>
    </div>
  );

  const diferenca = (centavos: number) => (
    <div className={`d-flex justify-content-between gap-3 ${centavos === 0 ? "text-success" : "text-danger fw-bold"}`}>
      <span>{centavos === 0 ? "Fecha com o total impresso" : "Diferença para o total impresso"}</span>
      <span>{reais(centavos)}</span>
    </div>
  );

  const salvar = (evento: FormEvent) => {
    evento.preventDefault();
    onSalvar({ total_informado_centavos: Math.round(Number(total) * 100), justificativa: justificativa.trim() || null });
  };

  return (
    <div className={`card mb-3 ${fecha ? "border-success" : "border-danger"}`}>
      <div className="card-body">
        <div className="row g-3 small">
          <div className="col-12 col-md-6">
            <h6>Leitura do documento</h6>
            {linha("Compras, parcelas e encargos", documento.lancaveis_centavos)}
            {linha("Estornos", 0 - documento.estornos_centavos)}
            {linha("Saldo anterior", documento.saldo_anterior_centavos)}
            {linha("Pagamentos", 0 - documento.pagamentos_centavos)}
            {linha("Soma das linhas", documento.calculado_centavos, true)}
            {diferenca(documento.diferenca_centavos)}
          </div>
          <div className="col-12 col-md-6">
            <h6>Fatura no app{!fatura.existe && " (ainda não existe)"}</h6>
            {fatura.vencimento && <div className="text-muted">Vence {dataBr(fatura.vencimento)}{fatura.paga && " · já paga"}</div>}
            {linha("Total hoje", fatura.total_app_atual_centavos)}
            {linha("A lançar", fatura.total_a_lancar_centavos)}
            {linha("Total depois de efetivar", fatura.total_app_depois_centavos, true)}
            {diferenca(fatura.diferenca_centavos)}
          </div>
        </div>

        {efeito.avisos.map((aviso) => (
          <div key={aviso} className="alert alert-warning py-2 small mt-3 mb-0">
            {aviso}
          </div>
        ))}
        {efeito.contas.map((c) => (
          <div key={c.conta_id} className="small mt-2">
            <strong>{c.conta}:</strong> saldo {reais(c.saldo_atual_centavos)} → {reais(c.saldo_depois_centavos)}
          </div>
        ))}

        {efeito.so_no_app.length > 0 && (
          <div className="small mt-3">
            <h6>Só no app (não apareceu no documento)</h6>
            {efeito.so_no_app.map((t) => (
              <div key={t.id}>
                {dataBr(t.data)} · {t.descricao} · {t.valor_centavos === null ? "sem valor" : reais(t.valor_centavos)}
              </div>
            ))}
            <div className="text-muted">Nada é apagado aqui. Se algum estiver errado, corrija na tela da fatura.</div>
          </div>
        )}

        {efeito.parcelas_futuras.length > 0 && (
          <div className="small mt-3">
            <h6>Parcelas que serão criadas nas próximas faturas</h6>
            {efeito.parcelas_futuras.map((p) => (
              <div key={p.fatura}>
                Fatura {mesBr(p.fatura)}: {reais(p.valor_centavos)}
              </div>
            ))}
          </div>
        )}

        <form className="row g-2 mt-2 align-items-end" onSubmit={salvar}>
          <div className="col-12 col-md-3">
            <label className="form-label small" htmlFor="total-impresso">Total impresso na fatura</label>
            <input
              id="total-impresso"
              type="number"
              step="0.01"
              className="form-control form-control-sm"
              value={total}
              onChange={(e) => setTotal(e.target.value)}
              required
            />
          </div>
          <div className="col-12 col-md-7">
            <label className="form-label small" htmlFor="justificativa">Justificativa (necessária se o total não fechar)</label>
            <input
              id="justificativa"
              type="text"
              maxLength={2000}
              className="form-control form-control-sm"
              value={justificativa}
              onChange={(e) => setJustificativa(e.target.value)}
            />
          </div>
          <div className="col-12 col-md-2 text-end">
            <button type="submit" className="btn btn-sm btn-primary" disabled={salvando}>
              Salvar conferência
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
