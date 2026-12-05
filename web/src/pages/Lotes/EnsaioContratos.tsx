import type { EfeitoContratos, LoteItem, ParcelaPrevista } from "../../types/lote";
import { dataBr, reais } from "./formatos";

type Props = { efeito: EfeitoContratos; itens: LoteItem[] };

const parcela = (p: ParcelaPrevista) => (
  <tr key={p.numero}>
    <td>{p.numero}</td>
    <td>{dataBr(p.vencimento)}</td>
    <td className="text-end">{reais(p.principal_centavos)}</td>
    <td className="text-end">{reais(p.juros_centavos)}</td>
    <td className="text-end">{reais(p.valor_centavos)}</td>
  </tr>
);

/** Como recorrências, empréstimos e saldos ficariam se os itens selecionados fossem gravados. Nada foi gravado ainda. */
export function EnsaioContratos({ efeito, itens }: Props) {
  const descricao = (ref: string) => itens.find((item) => item.ref === ref)?.descricao ?? ref;

  return (
    <div className={`card mt-3 ${efeito.operacoes.some((o) => !o.ok) ? "border-danger" : ""}`}>
      <div className="card-body small">
        <h6 className="card-title">O que acontece ao efetivar</h6>
        {efeito.operacoes.length === 0 && <div className="text-muted">Nenhum item selecionado.</div>}

        {efeito.operacoes.map((o) => (
          <div key={o.ref} className="mb-2">
            <div className={o.ok ? "" : "text-danger"}>
              <strong>{descricao(o.ref)}:</strong> {o.texto}
            </div>
            {o.proximas_ocorrencias && o.proximas_ocorrencias.length > 0 && (
              <div className="text-muted">Próximas datas: {o.proximas_ocorrencias.map(dataBr).join(", ")}</div>
            )}
            {o.cronograma && (
              <>
                <div className="text-muted">
                  Saldo devedor {reais(o.cronograma.saldo_devedor_centavos)} · {o.cronograma.parcelas_abertas} parcela(s) em aberto
                  {o.cronograma.prazo_aberto && " (prazo em aberto)"} · a pagar {reais(o.cronograma.a_pagar_centavos)}, sendo{" "}
                  {reais(o.cronograma.juros_a_pagar_centavos)} de juros
                </div>
                {o.cronograma.proximas.length > 0 && (
                  <details>
                    <summary>Ver parcelas</summary>
                    <div className="table-responsive">
                      <table className="table table-sm mb-0">
                        <thead>
                          <tr>
                            <th>Nº</th>
                            <th>Vencimento</th>
                            <th className="text-end">Principal</th>
                            <th className="text-end">Juros</th>
                            <th className="text-end">Valor</th>
                          </tr>
                        </thead>
                        <tbody>
                          {o.cronograma.proximas.map(parcela)}
                          {o.cronograma.ultima && (
                            <>
                              <tr>
                                <td colSpan={5} className="text-center text-muted">…</td>
                              </tr>
                              {parcela(o.cronograma.ultima)}
                            </>
                          )}
                        </tbody>
                      </table>
                    </div>
                  </details>
                )}
              </>
            )}
          </div>
        ))}

        {efeito.avisos.map((aviso) => (
          <div key={aviso} className="text-danger">{aviso}</div>
        ))}
        {efeito.lancamentos_criados > 0 && <div>{efeito.lancamentos_criados} lançamento(s) serão criados.</div>}
        {efeito.contas.map((c) => (
          <div key={c.conta_id}>
            <strong>{c.conta}:</strong> saldo {reais(c.saldo_atual_centavos)} → {reais(c.saldo_depois_centavos)}
            {c.a_pagar_centavos > 0 && ` · ${reais(c.a_pagar_centavos)} a pagar`}
            {c.a_receber_centavos > 0 && ` · ${reais(c.a_receber_centavos)} a receber`}
          </div>
        ))}
        {efeito.cartoes.map((c) => (
          <div key={`${c.cartao_id}-${c.fatura}`}>
            <strong>{c.cartao}</strong>, fatura {c.fatura.split("-").reverse().join("/")}: {reais(c.valor_centavos)}
          </div>
        ))}
      </div>
    </div>
  );
}
