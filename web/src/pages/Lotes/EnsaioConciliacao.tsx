import type { EfeitoConciliacao, LoteItem } from "../../types/lote";
import { reais } from "./formatos";

type Props = {
  efeito: EfeitoConciliacao;
  itens: LoteItem[];
  salvando: boolean;
  onFinalizar: (finalizar: boolean) => void;
};

const valor = (centavos: number | null) => (centavos === null ? "não informado" : reais(centavos));

/** Como a conciliação ficaria se as propostas selecionadas fossem gravadas agora. Nada foi gravado ainda. */
export function EnsaioConciliacao({ efeito, itens, salvando, onFinalizar }: Props) {
  const { antes, depois } = efeito;
  const descricao = (ref: string) => itens.find((item) => item.ref === ref)?.descricao ?? ref;

  return (
    <div className={`card mb-3 ${efeito.resolucoes.some((r) => !r.ok) ? "border-danger" : ""}`}>
      <div className="card-body small">
        <h6>O que acontece ao efetivar</h6>
        {efeito.resolucoes.length === 0 && <div className="text-muted">Nenhuma proposta selecionada.</div>}
        {efeito.resolucoes.map((r) => (
          <div key={r.ref} className={r.ok ? "" : "text-danger"}>
            <strong>{descricao(r.ref)}:</strong> {r.texto}
          </div>
        ))}

        <div className="row g-3 mt-1">
          <div className="col-12 col-md-6">
            <h6>Pendências</h6>
            <div>Linhas sem destino: {antes.linhas} → {depois.linhas}</div>
            <div>Só no app: {antes.so_no_app} → {depois.so_no_app}</div>
          </div>
          <div className="col-12 col-md-6">
            <h6>Saldo</h6>
            <div>Banco: {valor(depois.saldo_banco_centavos)}</div>
            <div>App: {valor(antes.saldo_app_centavos)} → {valor(depois.saldo_app_centavos)}</div>
            {depois.diferenca_centavos !== null && (
              <div className={depois.diferenca_centavos === 0 ? "text-success" : "text-danger fw-bold"}>
                Diferença depois: {reais(depois.diferenca_centavos)}
              </div>
            )}
          </div>
        </div>

        {efeito.contas.map((c) => (
          <div key={c.conta_id} className="mt-1">
            <strong>{c.conta}:</strong> saldo atual {reais(c.saldo_atual_centavos)} → {reais(c.saldo_depois_centavos)}
          </div>
        ))}

        <label className="form-check mt-3 mb-0">
          <input
            type="checkbox"
            className="form-check-input"
            checked={efeito.finalizar}
            disabled={salvando}
            onChange={(e) => onFinalizar(e.target.checked)}
          />
          <span className="form-check-label">Finalizar o mês ao efetivar</span>
        </label>
        {!efeito.pode_finalizar && <div className="text-muted">{efeito.impedimento_finalizar}</div>}
      </div>
    </div>
  );
}
