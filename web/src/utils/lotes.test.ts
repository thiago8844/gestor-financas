import { describe, expect, it } from "vitest";
import type { EfeitoConciliacao, EfeitoFatura, Lote, LoteItem, EfeitoContratos } from "../types/lote";
import { bloqueioEfetivar, montarEdicao, paraFormulario, rotuloMotivoLote } from "./lotes";

const item: LoteItem = {
  id: 1, ref: "a", acao: "DESPESA", descricao: "Feira", valor_centavos: 5000, data: "2026-10-05",
  conta_id: 2, cartao_id: null, conta_destino_id: null, category_id: 3, budget_id: null, pago: true,
  origem: null, selecionada: true, revisar: false, motivo: null, candidatos: [], editado_pelo_usuario: false,
};

describe("lotes do agente", () => {
  it("não envia nada quando nada mudou", () => {
    expect(montarEdicao(item, paraFormulario(item))).toBeNull();
  });

  it("envia só o que mudou, com o valor em centavos", () => {
    expect(montarEdicao(item, { ...paraFormulario(item), valor: "19.99", category_id: "" })).toEqual({
      valor_centavos: 1999,
      category_id: null,
    });
  });

  it("troca a forma de informar o pagamento junto com o número de parcelas", () => {
    expect(montarEdicao(item, { ...paraFormulario(item), parcelas: "3" })).toEqual({ parcelas: 3, parcelas_pagas: 0 });

    const parcelado: LoteItem = { ...item, pago: undefined, parcelas: 3, parcelas_pagas: 1 };
    expect(montarEdicao(parcelado, { ...paraFormulario(parcelado), parcelas: "1" })).toEqual({ parcelas: 1, pago: false });
  });

  it("rotula motivos e mantém o código desconhecido visível", () => {
    expect(rotuloMotivoLote("FATURA_JA_PAGA")).toBe("fatura já paga");
    expect(rotuloMotivoLote("NOVO")).toBe("NOVO");
    expect(rotuloMotivoLote(null)).toBeNull();
  });

  it("edita o número da parcela de uma linha de fatura", () => {
    const parcela: LoteItem = { ...item, acao: "PARCELA", pago: undefined, conta_id: null, parcela_atual: 3, parcelas_total: 10 };

    expect(montarEdicao(parcela, paraFormulario(parcela))).toBeNull();
    expect(montarEdicao(parcela, { ...paraFormulario(parcela), parcela_atual: "4" })).toEqual({ parcela_atual: 4 });
  });

  it("deixa efetivar fatura sem nada a lançar, mas exige justificativa se o total não fecha", () => {
    const lote = { tipo: "FATURA", itens: 2, selecionados: 0, para_revisar: 0, justificativa: null } as Lote;
    const efeito = (diferenca: number) =>
      ({ fatura: { diferenca_centavos: diferenca }, conferencia_documento: { diferenca_centavos: 0 } }) as EfeitoFatura;

    expect(bloqueioEfetivar(lote, efeito(0))).toBeNull();
    expect(bloqueioEfetivar(lote, efeito(150))).toContain("não fecha");
    expect(bloqueioEfetivar({ ...lote, justificativa: "tarifa em disputa" }, efeito(150))).toBeNull();
    expect(bloqueioEfetivar({ ...lote, tipo: "AVULSO" }, null)).toBe("Nenhum item selecionado");
  });

  it("só deixa finalizar a conciliação quando o ensaio permite", () => {
    const lote = { tipo: "CONCILIACAO", itens: 0, selecionados: 0, para_revisar: 0, finalizar: false } as Lote;
    const efeito = (podeFinalizar: boolean, ok = true) =>
      ({ resolucoes: [{ ref: "a", ok, texto: "" }], pode_finalizar: podeFinalizar, impedimento_finalizar: "saldo difere" }) as EfeitoConciliacao;

    expect(bloqueioEfetivar(lote, efeito(true))).toBe("Nenhuma proposta selecionada");
    expect(bloqueioEfetivar({ ...lote, finalizar: true }, efeito(true))).toBeNull();
    expect(bloqueioEfetivar({ ...lote, finalizar: true }, efeito(false))).toBe("saldo difere");
    expect(bloqueioEfetivar({ ...lote, selecionados: 1 }, efeito(false))).toBeNull();
    expect(bloqueioEfetivar({ ...lote, selecionados: 1 }, efeito(true, false))).toContain("recusa");
  });
});

describe("lote de contratos", () => {
  const lote = { tipo: "CONTRATOS", itens: 1, selecionados: 1, para_revisar: 0 } as Lote;

  it("bloqueia enquanto o ensaio recusar algum item", () => {
    const efeito = { operacoes: [{ ref: "a", ok: false, texto: "x" }] } as EfeitoContratos;

    expect(bloqueioEfetivar(lote, efeito)).toBe("Há itens que o Gestor recusa");
    expect(bloqueioEfetivar(lote, { ...efeito, operacoes: [] })).toBeNull();
    expect(bloqueioEfetivar({ ...lote, selecionados: 0 }, { ...efeito, operacoes: [] })).toBe("Nenhum item selecionado");
  });
});
